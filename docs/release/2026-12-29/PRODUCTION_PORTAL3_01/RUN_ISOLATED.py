#!/usr/bin/env python3
"""Ensaya el plan consolidado exclusivamente en un contenedor nuevo sin red."""
import argparse
import csv
import os
import secrets
from pathlib import Path
import subprocess as sp
import sys
import tempfile
import time

sys.dont_write_bytecode = True
import INSTALL as release

IMAGE = 'docker.io/library/mariadb:10.11.19'
SCHEMA = release.SCHEMA
PLESK_SQL_MODE = 'ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
OBJECT_SQL = """
SELECT 'TABLE',TABLE_NAME,'','' FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
UNION ALL SELECT 'INDEX',CONCAT(TABLE_NAME,'.',INDEX_NAME),TABLE_NAME,
 GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() GROUP BY TABLE_NAME,INDEX_NAME
UNION ALL SELECT 'FK',CONSTRAINT_NAME,TABLE_NAME,CONCAT(REFERENCED_TABLE_NAME,':',UPDATE_RULE,':',DELETE_RULE)
 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
UNION ALL SELECT 'CHECK',CONCAT(TABLE_NAME,'.',CONSTRAINT_NAME),TABLE_NAME,''
 FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
UNION ALL SELECT 'TRIGGER',TRIGGER_NAME,EVENT_OBJECT_TABLE,CONCAT(ACTION_TIMING,' ',EVENT_MANIPULATION)
 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
UNION ALL SELECT 'ROUTINE',ROUTINE_NAME,'',ROUTINE_TYPE
 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
UNION ALL SELECT 'GENERATED',CONCAT(TABLE_NAME,'.',COLUMN_NAME),TABLE_NAME,EXTRA
 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND IS_GENERATED='ALWAYS'
ORDER BY 1,2;
"""


def pod(*args):
    return sp.check_output(['podman', *args], text=True).strip()


def checkpoint(label):
    print('PASS', label, flush=True)


def reject(action, expected):
    try:
        action()
    except ValueError as error:
        release.require(expected in str(error), str(error))
    else:
        raise RuntimeError('No se rechazó: ' + expected)


def snapshot(query, tables):
    return query(''.join(f'SHOW CREATE TABLE `{table}`; SELECT * FROM `{table}` ORDER BY id;\n'
                         for table in tables))


def exercise(api, batches, cid, record, runtime_socket=None):
    base = ['podman', 'exec', '-i', cid, *release.CLIENT, '-uroot']
    if runtime_socket is not None:
        base.append('--socket=/isolated/db.sock')

    def sql(body, schema=SCHEMA, error=None):
        result = sp.run(base + ([schema] if schema else []), input=body, text=True,
                        capture_output=True, timeout=60)
        if error:
            release.require(result.returncode and error in result.stderr, result.stderr)
        else:
            release.require(result.returncode == 0, result.stderr)
        return result.stdout

    version = sql('SELECT VERSION(),@@skip_networking,@@port;', None)
    release.require(version.startswith('10.11.19-MariaDB') and version.endswith('\t1\t0\n'), version)
    print('MARIADB', version.strip())
    fixture = api.read('tests/erp.sql')
    sql(f'CREATE DATABASE {SCHEMA} COLLATE utf8mb3_general_ci;', None)
    sql(fixture)
    tables = sql('SHOW TABLES;').splitlines()
    before_erp = snapshot(sql, tables)
    identity = sql('SELECT @@hostname,@@server_id,@@socket,CURRENT_USER();').strip().split('\t')
    release.check_identity(sql, *identity)
    reject(lambda: release.check_identity(lambda q: sql(q, 'mysql'), *identity), 'Identidad SQL')
    reject(lambda: release.check_identity(sql, 'wrong-host', *identity[1:]), 'Identidad SQL')
    initial_mode = sql('SELECT @@SESSION.sql_mode,@@GLOBAL.sql_mode;')
    expected_initial_mode = PLESK_SQL_MODE + '\t' + PLESK_SQL_MODE + '\n'
    release.require(initial_mode == expected_initial_mode, 'No se reprodujo el sql_mode inicial de Plesk: ' + initial_mode)
    reject(lambda: release.require_session_sql_mode(sql), 'sql_mode de sesión incompatible')
    checkpoint('bloqueo original sql_mode de Plesk reproducido')

    def prepared_preflight(query):
        set_statements = []
        def observe(statement):
            if statement.lstrip().upper().startswith('SET SESSION SQL_MODE'):
                set_statements.append(statement)
            return query(statement)
        reject(lambda: release.prepare_session(observe, 'wrong-host', *identity[1:]), 'Identidad SQL')
        release.require(not set_statements, 'Identidad incorrecta alcanzó SET SESSION')
        release.require(query('SELECT @@SESSION.sql_mode;').strip() == PLESK_SQL_MODE,
                        'La identidad incorrecta cambió sql_mode')
        global_before = query('SELECT @@GLOBAL.sql_mode;').strip()
        release.require(global_before == PLESK_SQL_MODE, 'sql_mode global inicial incorrecto')
        configured = release.prepare_session(query, *identity)
        release.require(configured == release.SQL_MODE_REQUIRED, 'Readback de sql_mode incorrecto')
        release.require(query('SELECT @@GLOBAL.sql_mode;').strip() == global_before,
                        'La inicialización cambió el sql_mode global')
        release.require(sql('SELECT @@SESSION.sql_mode,@@GLOBAL.sql_mode;') == expected_initial_mode,
                        'Una conexión independiente heredó incorrectamente el sql_mode de sesión')
        release.check_clean(query, api)
        release.require(release.require_session_sql_mode(query) == release.SQL_MODE_REQUIRED,
                        'El preflight perdió sql_mode en su conexión')
        checkpoint('preflight completo, identidad antes de SET SESSION y global intacto')

    api.session(base + [SCHEMA], prepared_preflight)

    sql('CREATE DATABASE incompatible COLLATE utf8mb3_general_ci;', None)
    sql(fixture, 'incompatible')
    sql('ALTER TABLE op_rh_puestos MODIFY id INT NOT NULL;', 'incompatible')
    reject(lambda: release.check_clean(lambda q: sql(q, 'incompatible'), api), 'op_rh_puestos.id')
    reject(lambda: api.guard(sql, 'BASE'), 'op_rh_personal_localidad_version')
    reject(lambda: api.guard(sql, 'REMOTE'), 'Diferencia estructural BASE')
    checkpoint('orden, padre incompatible y dependencias ausentes')

    existing = set(sql(OBJECT_SQL).splitlines())
    catalog = {}
    descriptors = {body: (phase, name) for phase, batch in batches.items() for name, body in batch}
    origins = {}
    with (release.HERE / 'MIGRATION_MANIFEST.tsv').open() as f:
        for row in csv.DictReader(f, delimiter='\t'):
            origins[row['file']] = row

    def tracked(query, body):
        nonlocal existing
        result = query(body)
        if body in descriptors:
            phase, name = descriptors[body]
            current = set(query(OBJECT_SQL).splitlines())
            for item in existing - current:
                catalog.pop(item, None)
            for item in current - existing:
                catalog[item] = origins[name]
            existing = current
        return result

    hist = {}
    def after_base(query):
        reject(lambda: api.guard(query, 'REMOTE'), 'op_rh_v2_portal_worker_identity')
        query(api.read('tests/history_rows.sql'))
        for table in ('op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada'):
            original = query(f"SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{table}';").strip()
            hist[table] = (original, query(f'SELECT {original} FROM {table} ORDER BY id;'))

    if record:
        # Esta ruta solo genera evidencia en la instancia desechable. INSTALL.py
        # siempre compara contra firmas versionadas.
        original_verify = release.verify_portal
        release.verify_portal = lambda query, tables: None
    try:
        def install_in_one_session(query):
            global_before = query('SELECT @@GLOBAL.sql_mode;').strip()
            release.prepare_session(query, *identity)
            release.require(release.require_session_sql_mode(query) == release.SQL_MODE_REQUIRED,
                            'sql_mode de instalación no quedó inicializado')
            release.require(query('SELECT @@GLOBAL.sql_mode;').strip() == global_before == PLESK_SQL_MODE,
                            'sql_mode global cambió al preparar instalación')
            release.check_clean(query, api)
            release.install(lambda body: tracked(query, body), api, batches, after_base=after_base)
            release.verify_final(query, api)
            release.require(release.require_session_sql_mode(query) == release.SQL_MODE_REQUIRED,
                            'La instalación o postflight perdió sql_mode en la misma conexión')
            release.require(query('SELECT @@GLOBAL.sql_mode;').strip() == global_before,
                            'La instalación modificó sql_mode global')

        api.session(base + [SCHEMA], install_in_one_session)
    finally:
        if record:
            release.verify_portal = original_verify
    signatures = sql((release.HERE / 'POSTFLIGHT_READ_ONLY.sql').read_text())
    if record:
        (release.HERE / 'PORTAL3_SIGNATURES.tsv').write_text(signatures)
    release.require(sql('SELECT @@SESSION.sql_mode,@@GLOBAL.sql_mode;') == expected_initial_mode,
                    'Una conexión nueva heredó sql_mode de la conexión de instalación')

    def separate_postflight(query):
        global_before = query('SELECT @@GLOBAL.sql_mode;').strip()
        release.prepare_session(query, *identity)
        release.verify_final(query, api)
        release.require(release.require_session_sql_mode(query) == release.SQL_MODE_REQUIRED,
                        'Postflight en conexión nueva perdió sql_mode')
        release.require(query('SELECT @@GLOBAL.sql_mode;').strip() == global_before == PLESK_SQL_MODE,
                        'Postflight modificó sql_mode global')

    api.session(base + [SCHEMA], separate_postflight)
    checkpoint('47 migraciones y firmas API BASE/FINAL y Portal3')

    release.require(before_erp == snapshot(sql, tables), 'ERP modificado')
    for table, (columns, before) in hist.items():
        release.require(before == sql(f'SELECT {columns} FROM {table} ORDER BY id;'), table)
        sql(f'UPDATE {table} SET id=id+1;', error='1644 (45000)')
        sql(f'DELETE FROM {table};', error='1644 (45000)')
    sql("""INSERT INTO op_rh_v2_marcaciones_crudas
      (event_uuid,id_dispositivo,referencia_externa_personal,source_timestamp_raw,recibido_at_utc)
      VALUES ('fixture',1,'synthetic','2026-01-01 00:00:00','2026-01-01');""", error='1062')
    checkpoint('integridad ERP, RAW, J1/J2 e idempotencia biométrica')

    sql("""INSERT INTO op_rh_v2_portal_worker_identity
      (id_usuario,id_personal,valido_desde_utc,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc)
      VALUES (1,1,'2026-01-01',2,'fixture identity','{}','2026-01-01');""")
    auth = """INSERT INTO op_rh_v2_portal_remote_attendance_authorizations
      (identity_id,workplace_id,valido_desde_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES """
    args = ",1,'2026-01-01',2,'fixture authorization','checador.asistencia.remota.administrar','{}','2026-01-01');"
    sql(auth + '(1' + args)
    sql(auth + '(2' + args, error='1644 (45000)')
    sql(auth + '(1' + args, error='1644 (45000)')
    operation = """INSERT INTO op_rh_v2_portal_capture_operations
      (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,
       operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc)
      VALUES ('11111111-1111-4111-8111-111111111111',1,1,{},1,1,'CHALLENGE_REQUIRED',
       REPEAT('a',64),REPEAT('b',64),'2026-01-02','2026-01-03');"""
    sql(operation.format(2), error='1452')
    sql(operation.format(1))
    sql(operation.format(1), error='1062')
    for table in ('op_rh_v2_portal_worker_identity_audit',
                  'op_rh_v2_portal_remote_attendance_authorization_audit'):
        release.require(sql(f'SELECT COUNT(*) FROM {table};') == '1\n', table)
        sql(f'DELETE FROM {table};', error='1644 (45000)')
    checkpoint('identidad, autorización, auditoría y vínculo SQL de captura')

    sql("""INSERT INTO op_rh_v2_m06_responsibility_workplace_control
      (id_localidad,ultima_version_numero,creado_at_utc,actualizado_at_utc) VALUES (1,0,NOW(),NOW());""")
    sql(api.read('tests/m06_rows.sql'))
    for suffix in ('positions', 'users'):
        sql(f'UPDATE op_rh_v2_m06_responsibility_rule_{suffix} SET id_rule=id_rule WHERE id_rule=1;')
    sql('START TRANSACTION; DELETE FROM op_rh_v2_m06_responsibility_rule_users WHERE id_rule=1; ROLLBACK;')
    sql(api.read('tests/m06_published.sql'))
    for suffix in ('positions', 'users'):
        sql(f'UPDATE op_rh_v2_m06_responsibility_rule_{suffix} SET id_rule=4 WHERE id_rule=4;', error='1644 (45000)')
    sql('DELETE FROM op_rh_v2_m06_responsibility_rule_users WHERE id_rule=4;', error='1644 (45000)')
    release.require(sql("SELECT estado FROM op_rh_v2_m06_responsibility_versions WHERE id=2;") == 'PUBLISHED\n', 'M06 publicación')
    checkpoint('tres triggers M06, publicación y protecciones de versión')
    if runtime_socket is not None:
        marker = secrets.token_hex(24)
        sql("CREATE DATABASE fixture_control; CREATE TABLE fixture_control.instance (marker CHAR(48));"
            f"INSERT INTO fixture_control.instance VALUES ('{marker}');")
        sp.run(['php', str(release.HERE / 'VERIFY_M11_FIXTURE.php'), str(runtime_socket)],
               cwd=release.ROOT, env={'PATH': os.environ['PATH'], 'CHECADOR_SYNTHETIC_MARKER': marker},
               check=True, timeout=30)
        checkpoint('servicio Portal3 M11 sobre esquema conjunto, cinco reglas, vigencia y auditoría')
    else:
        print('OMITIDO servicio Portal3 M11: usar --with-portal-runtime desde el candidato con vendor')
    sql((release.HERE / 'ESMEGAS_READ_ONLY.sql').read_text())
    checkpoint('consultas Esmegas de solo lectura compiladas')

    def second_install(query):
        release.prepare_session(query, *identity)
        reject(lambda: release.check_clean(query, api), 'Preflight bloqueado')
    api.session(base + [SCHEMA], second_install)
    reject(lambda: api.guard(sql, 'REMOTE'), 'Diferencia estructural BASE')
    sql('ALTER TABLE op_rh_v2_calculos_jornada ADD COLUMN fixture_drift INT NULL;')
    def partial_postflight(query):
        release.prepare_session(query, *identity)
        reject(lambda: release.verify_final(query, api), 'Diferencia estructural FINAL')
    api.session(base + [SCHEMA], partial_postflight)
    checkpoint('segunda instalación y estructura parcial rechazadas')

    fields = ('owner','kind','object','phase','file','sha256','status','dependencies','catalog_detail','verification','partial_risk')
    output = ['\t'.join(fields)]
    for entry, row in sorted(catalog.items(), key=lambda item:(item[1]['owner'],item[0])):
        kind, name, table, detail = entry.split('\t')
        output.append('\t'.join((row['owner'],kind,name,row['phase'],row['file'],row['sha256'],
            row['status'], table or 'ver FK por tabla', detail, 'POSTFLIGHT_READ_ONLY.sql',
            'DDL persistente si falla la fase')))
    if record:
        (release.HERE / 'OBJECT_OWNERSHIP.tsv').write_text('\n'.join(output) + '\n')
    else:
        release.require((release.HERE / 'OBJECT_OWNERSHIP.tsv').read_text().splitlines() == output,
                        'El inventario difiere')
    checkpoint('inventario de objetos reproducido')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('api_archive', type=Path)
    parser.add_argument('--record-synthetic-inventory', action='store_true')
    parser.add_argument('--with-portal-runtime', action='store_true')
    args = parser.parse_args()
    release.require(pod('info', '--format', '{{.Host.Security.Rootless}}') == 'true', 'Podman rootless')
    with tempfile.TemporaryDirectory(prefix='checador-prod-synthetic-') as directory:
        api = release.api_module(release.extract_api(args.api_archive, Path(directory)))
        batches = release.plan(api)
        mount, socket_arg, runtime_socket = [], [], None
        if args.with_portal_runtime:
            release.require((release.ROOT / 'vendor/autoload.php').is_file(), 'Dependencias Composer requeridas')
            socket_dir = Path(directory) / 'socket'
            socket_dir.mkdir()
            # El directorio padre es 0700. MariaDB corre con un UID de contenedor.
            socket_dir.chmod(0o777)
            mount = ['-v', f'{socket_dir}:/isolated:Z']
            socket_arg = ['--socket=/isolated/db.sock']
            runtime_socket = socket_dir / 'db.sock'
        cid = pod('run','--rm','-d','--pull=never','--network=none', *mount,
                  '--hostname','checador-prod-synthetic','-e','MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes',
                  IMAGE,'--skip-networking','--port=0','--sql-mode=' + PLESK_SQL_MODE, *socket_arg)
        try:
            for _ in range(120):
                logs = sp.run(['podman','logs',cid], capture_output=True, text=True)
                if 'MariaDB init process done' in logs.stdout + logs.stderr:
                    probe = sp.run(['podman','exec',cid,'mariadb-admin','--no-defaults','--protocol=socket', *socket_arg,'ping'],
                                   stdout=sp.DEVNULL, stderr=sp.DEVNULL)
                    if probe.returncode == 0:
                        break
                time.sleep(.25)
            else:
                raise RuntimeError('MariaDB no inició')
            release.require(pod('inspect','--format','{{.HostConfig.NetworkMode}}',cid) == 'none', 'Red')
            exercise(api, batches, cid, args.record_synthetic_inventory, runtime_socket)
        finally:
            sp.run(['podman','rm','-f','-v',cid], stdout=sp.DEVNULL, check=True)


if __name__ == '__main__':
    main()
