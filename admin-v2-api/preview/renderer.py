"""Socket-activated, single-job renderer for site-generated DOCX contracts only."""

import io
import os
from pathlib import Path
import signal
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import xml.etree.ElementTree as ET
import zipfile


MAX_INPUT = 2 * 1024 * 1024
MAX_OUTPUT = 8 * 1024 * 1024
MAX_PAGES = 12
SLOT = threading.BoundedSemaphore(1)
PARTS = {
    '[Content_Types].xml', '_rels/.rels', 'word/_rels/document.xml.rels',
    'docProps/app.xml', 'docProps/core.xml', 'docProps/custom.xml',
    'word/document.xml', 'word/numbering.xml', 'word/styles.xml', 'word/fontTable.xml',
    'word/settings.xml', 'word/theme/theme1.xml', 'word/media/image1.png',
}


def validate_and_prepare(package: bytes, body: bytes) -> bytes:
    """Reject unfamiliar packages. Never extract paths, load macros or follow linked resources."""
    with zipfile.ZipFile(io.BytesIO(package)) as doc:
        names = set(doc.namelist())
        if ('word/document.xml' not in names or not names <= PARTS or len(names) != len(doc.infolist())
                or sum(info.file_size for info in doc.infolist()) > MAX_OUTPUT):
            raise ValueError('package')
        for name in names:
            data = body if body and name == 'word/document.xml' else doc.read(name)
            if name.endswith('.png'):
                if not data.startswith(b'\x89PNG\r\n\x1a\n'):
                    raise ValueError('image')
                continue
            if b'<!DOCTYPE' in data.upper() or b'\x00' in data:
                raise ValueError('xml')
            root = ET.fromstring(data)
            if name.endswith('.rels'):
                for rel in root:
                    target = rel.get('Target', '')
                    if rel.get('TargetMode', 'Internal') != 'Internal' or ':' in target or '..' in target:
                        raise ValueError('link')
            if name == 'word/document.xml' and any(
                node.tag.rsplit('}', 1)[-1] in {'instrText', 'fldSimple', 'altChunk', 'object'}
                for node in root.iter()
            ):
                raise ValueError('field')
        if not body:
            return package  # signed: render the actual bytes, not a reconstruction
        draft = io.BytesIO()
        with zipfile.ZipFile(draft, 'w', compression=zipfile.ZIP_DEFLATED) as out:
            for name in doc.namelist():
                out.writestr(name, body if name == 'word/document.xml' else doc.read(name))
        return draft.getvalue()


def run(args: list[str], work: Path, timeout: int) -> None:
    env = dict(os.environ, HOME=str(work), TMPDIR=str(work), SAL_USE_VCLPLUGIN='svp',
               FONTCONFIG_FILE=str(Path(__file__).with_name('fonts.conf').resolve()),
               XDG_CACHE_HOME=str(work / 'cache'), LC_ALL='C.UTF-8', OMP_NUM_THREADS='1')
    with subprocess.Popen(args, cwd=work, env=env, start_new_session=True, stdin=subprocess.DEVNULL,
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as child:
        try:
            if child.wait(timeout=timeout):
                raise RuntimeError('conversion')
        except subprocess.TimeoutExpired:
            os.killpg(child.pid, signal.SIGKILL)
            raise


def render(package: bytes, body: bytes) -> list[bytes]:
    with tempfile.TemporaryDirectory(prefix='contract-') as folder:
        work = Path(folder)
        (work / 'source.docx').write_bytes(validate_and_prepare(package, body))
        run(['soffice', '-env:UserInstallation=' + (work / 'profile').as_uri(), '--headless',
             '--norestore', '--convert-to', 'pdf:writer_pdf_Export', '--outdir', '.', 'source.docx'], work, 11)
        run(['pdftoppm', '-png', '-scale-to', '2048', '-l', str(MAX_PAGES + 1), 'source.pdf', 'page'], work, 6)
        pages = sorted(work.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[1]))
        if not 1 <= len(pages) <= MAX_PAGES or sum(p.stat().st_size for p in pages) > MAX_OUTPUT:
            raise ValueError('page limit')
        return [p.read_bytes() for p in pages]


def handle(client: socket.socket) -> None:
    with client:
        try:
            client.settimeout(3)
            client.sendall(b'R')
            with client.makefile('rb') as stream:
                size, override = struct.unpack('!II', stream.read(8))
                if not 0 < size <= MAX_INPUT or override > MAX_INPUT:
                    raise ValueError('input limit')
                package, body = stream.read(size), stream.read(override)
                if len(package) != size or len(body) != override:
                    return
            pages = render(package, body)
            client.sendall(bytes([len(pages)]))
            for page in pages:
                client.sendall(struct.pack('!I', len(page)))
                client.sendall(page)
        except Exception as error:
            # Filenames, document contents, parser messages and engine output are private.
            print('preview failed:', type(error).__name__, file=sys.stderr, flush=True)
        finally:
            SLOT.release()


def serve(listener: socket.socket) -> None:
    while True:
        client, _ = listener.accept()
        if SLOT.acquire(blocking=False):
            threading.Thread(target=handle, args=(client,), daemon=True).start()
        else:
            with client:
                try:
                    client.sendall(b'B')
                except OSError:
                    pass


if __name__ == '__main__':
    os.umask(0o077)
    if len(sys.argv) == 2:  # local, single-user integration tests only
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
            listener.bind(sys.argv[1])
            listener.listen(4)
            serve(listener)
    elif os.getenv('LISTEN_PID') == str(os.getpid()) and os.getenv('LISTEN_FDS') == '1':
        serve(socket.socket(fileno=3))
    else:
        raise SystemExit('Expected systemd socket activation')
