#!/usr/bin/env python3
"""Pruebas locales del extractor y los manifiestos del paquete API."""
import argparse
import ast
import hashlib
import inspect
import io
from pathlib import Path
import shutil
import stat
import sys
import tarfile
import tempfile

sys.dont_write_bytecode = True
import INSTALL as release


def check(condition, message):
    if not condition:
        raise AssertionError(message)


def make_archive(path, entries):
    with tarfile.open(path, 'w:gz') as bundle:
        for name, kind, payload, linkname in entries:
            item = tarfile.TarInfo(name)
            if kind == 'file':
                item.size = len(payload)
                bundle.addfile(item, io.BytesIO(payload))
            elif kind == 'directory':
                item.type = tarfile.DIRTYPE
                bundle.addfile(item)
            elif kind == 'symlink':
                item.type = tarfile.SYMTYPE
                item.linkname = linkname
                bundle.addfile(item)
            elif kind == 'hardlink':
                item.type = tarfile.LNKTYPE
                item.linkname = linkname
                bundle.addfile(item)
            elif kind == 'special':
                item.type = tarfile.FIFOTYPE
                bundle.addfile(item)
            else:
                raise AssertionError('Fixture no soportado')


def reject_archive(label, entries):
    with tempfile.TemporaryDirectory(prefix='checador-tar-test-') as directory:
        root = Path(directory)
        archive = root / 'input.tar.gz'
        destination = root / 'private'
        destination.mkdir(mode=0o700)
        make_archive(archive, entries)
        try:
            with tarfile.open(archive, 'r:gz') as bundle:
                release.extract_tar_secure(bundle, destination)
        except (ValueError, OSError, tarfile.TarError):
            check(not list(destination.iterdir()), label + ': limpieza incompleta')
        else:
            raise AssertionError(label + ': archivo malicioso aceptado')


def run(api_archive, require_3112):
    version = '.'.join(map(str, sys.version_info[:3]))
    filter_present = 'filter' in inspect.signature(tarfile.TarFile.extractall).parameters
    if require_3112:
        check(sys.version_info[:3] == (3, 11, 2),
              'Se exige ejecutar con CPython 3.11.2 real; encontrado ' + version)
        check(not filter_present,
              'Este CPython 3.11.2 tiene backport de filter y no reproduce Plesk')
    print('PYTHON', version, 'tarfile.extractall.filter=' + ('present' if filter_present else 'absent'))
    for source in (release.HERE / 'INSTALL.py', release.HERE / 'RUN_ISOLATED.py', Path(__file__)):
        ast.parse(source.read_text(encoding='utf-8'), filename=str(source), feature_version=(3, 11))

    with tempfile.TemporaryDirectory(prefix='checador-valid-tar-') as directory:
        root = Path(directory)
        archive = root / 'valid.tar.gz'
        destination = root / 'private'
        destination.mkdir(mode=0o700)
        make_archive(archive, [
            ('docs/', 'directory', b'', ''),
            ('docs/release.txt', 'file', b'valid fixture\n', ''),
        ])
        with tarfile.open(archive, 'r:gz') as bundle:
            staging = release.extract_tar_secure(bundle, destination)
        result = staging / 'docs/release.txt'
        check(result.read_bytes() == b'valid fixture\n', 'Extracción válida incorrecta')
        check(stat.S_IMODE(result.stat().st_mode) == 0o600, 'Permiso de archivo no restrictivo')
        check(stat.S_IMODE((staging / 'docs').stat().st_mode) == 0o700,
              'Permiso de directorio no restrictivo')
    print('PASS extracción válida y permisos')

    reject_archive('ruta absoluta', [('/tmp/checador-escape', 'file', b'x', '')])
    reject_archive('path traversal', [('../checador-escape', 'file', b'x', '')])
    reject_archive('separador ambiguo', [('docs\\escape', 'file', b'x', '')])
    reject_archive('enlace simbólico', [('safe/link', 'symlink', b'', '../../outside')])
    reject_archive('enlace duro', [('safe/link', 'hardlink', b'', 'safe/file')])
    reject_archive('entrada duplicada', [
        ('safe/file', 'file', b'one', ''), ('safe/file', 'file', b'two', ''),
    ])
    reject_archive('colisión directorio repetido', [
        ('safe', 'directory', b'', ''), ('safe/', 'directory', b'', ''),
    ])
    reject_archive('archivo especial', [('safe/pipe', 'special', b'', '')])
    reject_archive('colisión archivo/directorio', [
        ('safe', 'file', b'x', ''), ('safe/child', 'file', b'y', ''),
    ])
    print('PASS rutas absolutas, traversal, enlaces, duplicados, especiales y colisiones')

    with tempfile.TemporaryDirectory(prefix='checador-manifest-test-') as directory:
        root = Path(directory)
        sample = root / 'sample.txt'
        sample.write_bytes(b'manifest fixture\n')
        digest = hashlib.sha256(sample.read_bytes()).hexdigest()
        (root / 'SHA256SUMS').write_text(digest + '  sample.txt\n', encoding='ascii')
        check(release.verify_sha256_manifest(root) == 1, 'Manifiesto válido no aceptado')
        sample.write_bytes(b'modified fixture\n')
        try:
            release.verify_sha256_manifest(root)
        except ValueError:
            pass
        else:
            raise AssertionError('Archivo modificado aceptado por su manifiesto')
    print('PASS manifiesto y rechazo de archivo modificado')

    with tempfile.TemporaryDirectory(prefix='checador-api-archive-test-') as directory:
        root = Path(directory)
        api_root = release.extract_api(api_archive, root)
        check((api_root / 'install.py').is_file(), 'No se extrajo el instalador API')
        python_files = sorted(api_root.rglob('*.py'))
        check(python_files, 'El paquete API no contiene scripts Python')
        for source in python_files:
            ast.parse(source.read_text(encoding='utf-8'), filename=str(source), feature_version=(3, 11))
        api = release.api_module(api_root)
        batches = release.plan(api)
        check(tuple(map(len, batches.values())) == (1, 40, 2, 2, 2),
              'Plan consolidado de migraciones incompleto')
        (api_root / 'install.py').write_text('modified fixture\n', encoding='utf-8')
        try:
            release.verify_sha256_manifest(api_root)
        except ValueError:
            pass
        else:
            raise AssertionError('Script API modificado aceptado por su manifiesto')
        changed = root / 'changed.tar.gz'
        shutil.copyfile(api_archive, changed)
        with changed.open('ab') as output:
            output.write(b'changed')
        try:
            release.extract_api(changed, root)
        except ValueError:
            pass
        else:
            raise AssertionError('Archivo API modificado aceptado')
    print('PASS scripts API con sintaxis Python 3.11, plan 47 migraciones y hashes originales')
    print('PASS paquete API oficial, manifiesto y hash exterior')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('api_archive', type=Path)
    parser.add_argument('--require-python-3112-no-filter', action='store_true')
    args = parser.parse_args()
    run(args.api_archive, args.require_python_3112_no_filter)


if __name__ == '__main__':
    main()
