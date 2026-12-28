#!/usr/bin/env python3
"""Instalación manual por fases en admongas_portal mediante socket institucional."""
import argparse
import csv
import hashlib
import importlib.util
import os
from pathlib import Path
import shutil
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
SQL_MODE_REQUIRED = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
MAX_ARCHIVE_MEMBERS = 4096
MAX_ARCHIVE_FILE_BYTES = 128 * 1024 * 1024
MAX_ARCHIVE_TOTAL_BYTES = 512 * 1024 * 1024


def require(condition, message):
    if not condition:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def _archive_parts(member):
    name = member.name
    require(isinstance(name, str) and name and '\x00' not in name and '\\' not in name,
            'Nombre de entrada inválido')
    require(not name.startswith('/'), 'Ruta absoluta en archivo API')
    if member.isdir() and name.endswith('/'):
        name = name[:-1]
    parts = name.split('/')
    require(all(part not in ('', '.', '..') for part in parts),
            'Path traversal o ruta no canónica en archivo API')
    require(not re.match(r'^[A-Za-z]:', parts[0]), 'Ruta con unidad en archivo API')
    require(not any(any(ord(char) < 0x20 for char in part) for part in parts),
            'Carácter de control en ruta del archivo API')
    return parts


def _ensure_private_directory(root, parts):
    current = root
    for part in parts:
        current = current / part
        try:
            current.mkdir(mode=0o700)
        except FileExistsError:
            pass
        current.lstat()
        require(current.is_dir() and not current.is_symlink(),
                'Colisión con archivo o enlace en extracción API')
        os.chmod(current, 0o700, follow_symlinks=False)
    return current


def _write_member(bundle, member, target):
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    if hasattr(os, 'O_NOFOLLOW'):
        flags |= os.O_NOFOLLOW
    descriptor = os.open(target, flags, 0o600)
    try:
        source = bundle.extractfile(member)
        require(source is not None, 'No se pudo leer un archivo regular del paquete API')
        remaining = member.size
        with os.fdopen(descriptor, 'wb') as output:
            descriptor = -1
            while remaining:
                chunk = source.read(min(1024 * 1024, remaining))
                require(chunk, 'Archivo truncado en paquete API')
                output.write(chunk)
                remaining -= len(chunk)
            require(source.read(1) == b'', 'Tamaño inconsistente en archivo del paquete API')
            output.flush()
            os.fchmod(output.fileno(), 0o600)
        source.close()
    finally:
        if descriptor >= 0:
            os.close(descriptor)


def extract_tar_secure(bundle, destination):
    """Extrae solo directorios y archivos regulares sin depender de tarfile filter."""
    require(destination.is_dir() and not destination.is_symlink(),
            'Destino padre de extracción inválido')
    members = bundle.getmembers()
    require(0 < len(members) <= MAX_ARCHIVE_MEMBERS, 'Cantidad de entradas fuera de límite')
    entries = {}
    total_bytes = 0
    for member in members:
        parts = _archive_parts(member)
        require(member.isdir() or member.isreg(),
                'Se rechazó enlace o archivo especial en paquete API')
        kind = 'directory' if member.isdir() else 'file'
        path = '/'.join(parts)
        require(path not in entries, 'Entrada duplicada o colisión en paquete API')
        if kind == 'file':
            require(0 <= member.size <= MAX_ARCHIVE_FILE_BYTES,
                    'Tamaño de archivo fuera de límite en paquete API')
            total_bytes += member.size
            require(total_bytes <= MAX_ARCHIVE_TOTAL_BYTES,
                    'Tamaño total fuera de límite en paquete API')
        entries[path] = kind

    for path, kind in entries.items():
        parts = path.split('/')
        for index in range(1, len(parts)):
            ancestor = '/'.join(parts[:index])
            require(entries.get(ancestor, 'directory') == 'directory',
                    'Colisión archivo/directorio en paquete API')

    staging = Path(tempfile.mkdtemp(prefix='checador-api-', dir=destination))
    os.chmod(staging, 0o700)
    try:
        for member in members:
            parts = _archive_parts(member)
            if member.isdir():
                _ensure_private_directory(staging, parts)
                continue
            parent = _ensure_private_directory(staging, parts[:-1])
            _write_member(bundle, member, parent / parts[-1])
        return staging
    except BaseException:
        shutil.rmtree(staging)
        raise


def verify_sha256_manifest(root, manifest_name='SHA256SUMS'):
    require(root.is_dir() and not root.is_symlink(), 'Raíz de manifiesto inválida')
    manifest = root / manifest_name
    require(manifest.is_file() and not manifest.is_symlink(),
            'Manifiesto de hashes ausente o no regular')
    seen = set()
    checked = 0
    for line in manifest.read_text(encoding='ascii').splitlines():
        match = re.fullmatch(r'([0-9a-fA-F]{64})  (.+)', line)
        require(match is not None, 'Formato inválido en manifiesto SHA-256')
        expected, name = match.groups()
        parts = name.split('/')
        require(not name.startswith('/') and '\\' not in name and
                all(part not in ('', '.', '..') for part in parts),
                'Ruta insegura en manifiesto SHA-256')
        require(name not in seen, 'Entrada duplicada en manifiesto SHA-256')
        seen.add(name)
        target = root.joinpath(*parts)
        current = root
        for part in parts:
            current = current / part
            require(not current.is_symlink(), 'Enlace en ruta del manifiesto SHA-256')
        require(target.is_file() and target.resolve().is_relative_to(root.resolve()),
                'Archivo del manifiesto SHA-256 ausente o fuera de raíz')
        require(digest(target) == expected.lower(), 'SHA-256 incorrecto: ' + name)
        checked += 1
    require(checked > 0, 'Manifiesto SHA-256 vacío')
    return checked


def extract_api(archive, destination):
    require(digest(archive) == API_HASH, 'SHA-256 incorrecto del archivo API')
    with tarfile.open(archive, 'r:gz') as bundle:
        members = bundle.getmembers()
        for member in members:
            path = '/'.join(_archive_parts(member))
            require(path.startswith(API_PATH + '/') or
                    (member.isdir() and (path == API_PATH or API_PATH.startswith(path + '/'))),
                    'Entrada fuera del paquete API')
        staging = extract_tar_secure(bundle, destination)
    api_root = staging / API_PATH
    try:
        require(api_root.is_dir() and not api_root.is_symlink(),
                'Raíz de paquete API ausente')
        verify_sha256_manifest(api_root)
        return api_root
    except BaseException:
        shutil.rmtree(staging)
        raise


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


def require_session_sql_mode(query):
    actual = query('SELECT @@SESSION.sql_mode;').rstrip('\n')
    require(actual == SQL_MODE_REQUIRED,
            'sql_mode de sesión incompatible: ' + actual)
    return actual


def initialize_session_sql_mode(query):
    query("SET SESSION sql_mode = '" + SQL_MODE_REQUIRED + "';")
    return require_session_sql_mode(query)


def prepare_session(query, hostname, server_id, socket, account):
    check_identity(query, hostname, server_id, socket, account)
    return initialize_session_sql_mode(query)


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
            prepare_session(query, args.hostname, args.server_id, args.socket, args.account)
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
