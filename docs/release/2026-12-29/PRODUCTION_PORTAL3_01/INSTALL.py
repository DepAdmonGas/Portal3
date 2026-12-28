#!/usr/bin/env python3
"""Instalación manual por fases en admongas_portal mediante socket institucional."""
import argparse
import csv
import hashlib
import importlib.util
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
import tempfile

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[3]
SCHEMA = 'admongas_portal'
API_HASH = '625965fb48781024cbf88d580b130710312f8ce34fbb5358668207626f98e64f'
API_PATH = 'docs/release/2026-12-29/PRODUCTION_API_02'
PHASES = ('ADSCRIPCION', 'BASE', 'IDENTIDAD', 'REMOTE', 'ROLES')
HISTORY_BLOCKERS = {
    'op_rh_personal_localidad_version' + suffix for suffix in (
        ' engine/collation', '.id', '.recorded_at_utc', '.supersedes_id',
        '.supersedes_id FK', '.valid_from_utc', '.valid_to_utc', '.worker_id FK',
        '.workplace_id FK',
    )
}
CLIENT = ['mariadb', '--no-defaults', '--protocol=socket', '--skip-reconnect',
          '--unbuffered', '--batch', '--skip-column-names', '--default-character-set=utf8mb4']


def require(condition, message):
    if not condition:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def extract_api(archive, destination):
    require(digest(archive) == API_HASH, 'SHA-256 incorrecto del archivo API')
    with tarfile.open(archive, 'r:gz') as bundle:
        members = bundle.getmembers()
        names = set()
        for member in members:
            path = Path(member.name)
            require(not path.is_absolute() and '..' not in path.parts and
                    member.name not in names and (member.isfile() or member.isdir()),
                    'Entrada insegura en archivo API')
            require(member.name.startswith(API_PATH + '/') or
                    (member.isdir() and (API_PATH + '/').startswith(member.name.rstrip('/') + '/')),
                    'Entrada fuera del paquete API')
            names.add(member.name)
        bundle.extractall(destination, filter='data')
    api_root = destination / API_PATH
    subprocess.run(['sha256sum', '--strict', '--quiet', '-c', 'SHA256SUMS'],
                   cwd=api_root, check=True)
    return api_root


def api_module(root):
    spec = importlib.util.spec_from_file_location('frozen_api_install', root / 'install.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def plan(api):
    subprocess.run(['sha256sum', '--strict', '--quiet', '-c', str(HERE / 'SHA256SUMS')],
                   cwd=ROOT, check=True)
    result = {phase: [] for phase in PHASES}
    with (HERE / 'MIGRATION_MANIFEST.tsv').open() as manifest:
        for row in csv.DictReader(manifest, delimiter='\t'):
            parent = api.ROOT if row['owner'] == 'API' else ROOT
            path = parent / row['file']
            require(path.resolve().is_relative_to(parent) and digest(path) == row['sha256'],
                    'Ruta o SHA-256 incorrecto: ' + row['file'])
            result[row['phase']].append((row['file'], path.read_text()))
    for phase in ('BASE', 'REMOTE'):
        require(result[phase] == api.plan(phase), 'Orden congelado API incompatible')
    require(tuple(map(len, result.values())) == (1, 40, 2, 2, 2), 'Plan incompleto')
    return result


def check_identity(query, hostname, server_id, socket, account):
    identity = query('SELECT DATABASE(),@@hostname,@@server_id,@@socket,CURRENT_USER();')
    require(identity.rstrip('\n').split('\t') == [SCHEMA, hostname, server_id, socket, account],
            'Identidad SQL incorrecta')
    require(query("SELECT VERSION() LIKE '10.11.19-MariaDB%';") == '1\n',
            'Versión MariaDB incompatible')


def check_clean(query, api):
    issues = query((HERE / 'PREFLIGHT_READ_ONLY.sql').read_text()).splitlines()
    # API BASE exige adscripción. En un esquema limpio aparecen estas faltas exactas.
    baseline = set(query(api.read('PREFLIGHT_READ_ONLY.sql')).splitlines())
    issues += sorted(baseline.symmetric_difference(HISTORY_BLOCKERS))
    require(not issues, 'Preflight bloqueado\n' + '\n'.join(issues))


def verify_portal(query, tables):
    signatures = (HERE / 'PORTAL3_SIGNATURES.tsv').read_text().splitlines()
    expected = '\n'.join(line for line in signatures if line.split('\t')[1] in tables) + '\n'
    require(query((HERE / 'POSTFLIGHT_READ_ONLY.sql').read_text()) == expected,
            'Firmas Portal3 difieren de la fase esperada')


def verify_final(query, api):
    api.verify(query, 'FINAL')
    verify_portal(query, PORTAL_TABLES)
    require(query('SELECT m06_required_trigger_count();') == '21\n', 'Sonda M06 incompatible')
    require(not query(api.read('PORTAL3_OWNER_READ_ONLY.sql')), 'Contrato propietario incompleto')


PORTAL_TABLES = (
    'op_rh_personal_localidad_version', 'op_rh_v2_portal_worker_identity',
    'op_rh_v2_portal_worker_identity_audit', 'op_rh_v2_portal_remote_attendance_authorizations',
    'op_rh_v2_portal_remote_attendance_authorization_audit',
    'op_rh_checador_periodicidad_version', 'op_rh_v2_turnos_confirmaciones_periodo',
)


def install(query, api, batches, after_base=lambda _: None, observe=lambda *_: None):
    for phase, batch in batches.items():
        print('FASE INICIO', phase, flush=True)
        if phase in ('BASE', 'REMOTE'):
            if phase == 'REMOTE':
                require(not query(api.read('PORTAL3_OWNER_READ_ONLY.sql')),
                        'Contrato propietario incompleto')
            # Delegar a las guardas y firmas originales. El observador solo se usa en ensayo.
            api.apply(query, phase, batch)
        else:
            for name, body in batch:
                print('Inicio', name, flush=True)
                require(not query(body), 'Salida inesperada de DDL Portal3')
                observe(query, phase, name)
                print('Completa', name, flush=True)
            tables = PORTAL_TABLES[:1] if phase == 'ADSCRIPCION' else (
                PORTAL_TABLES[:5] if phase == 'IDENTIDAD' else PORTAL_TABLES)
            verify_portal(query, tables)
        if phase == 'BASE':
            after_base(query)
        if phase == 'ROLES':
            verify_final(query, api)
        print('FASE COMPLETA', phase, flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=('preflight', 'install', 'postflight'))
    parser.add_argument('--api-archive', type=Path, required=True)
    for field in ('hostname', 'server-id', 'socket', 'account'):
        parser.add_argument('--' + field, required=True)
    args = parser.parse_args()
    require(os.path.isabs(args.socket) and 'MYSQL_PWD' not in os.environ
            and re.fullmatch(r'[A-Za-z0-9_.-]+@localhost', args.account),
            'Requiere socket absoluto y cuenta local sin contraseña en argumentos o entorno')
    with tempfile.TemporaryDirectory(prefix='checador-api-prod-') as directory:
        api = api_module(extract_api(args.api_archive, Path(directory)))
        batches = plan(api)
        def execute(query):
            check_identity(query, args.hostname, args.server_id, args.socket, args.account)
            if args.mode == 'postflight':
                verify_final(query, api)
                print('POSTFLIGHT OK')
                return
            if args.mode == 'install':
                require(query("SELECT GET_LOCK('checador_prod_api_01',0);") == '1\n',
                        'Instalación concurrente')
            check_clean(query, api)
            if args.mode == 'preflight':
                print('PREFLIGHT OK')
                return
            phrase = f'INSTALAR {SCHEMA} {args.hostname} {args.server_id}'
            require(sys.stdin.isatty() and input(f'Escriba «{phrase}»\n') == phrase,
                    'Sin confirmación interactiva')
            check_clean(query, api)
            install(query, api, batches)

        api.session(CLIENT + ['--socket=' + args.socket, '--user=' + args.account.split('@')[0],
                              SCHEMA], execute)


if __name__ == '__main__':
    try:
        main()
    except (ValueError, RuntimeError, OSError, subprocess.SubprocessError, tarfile.TarError) as error:
        sys.exit(f'DETENIDO: {error}. Conservar el registro y consultar PARTIAL_RECOVERY.md.')
