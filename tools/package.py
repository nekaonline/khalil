#!/usr/bin/env python3
"""Build source and split-public DirectAdmin archives; exclude secrets/runtime data."""
from pathlib import Path
import zipfile, hashlib, json, sys
ROOT=Path(__file__).resolve().parents[1]
OUTPUT=Path(sys.argv[1]).resolve() if len(sys.argv)>1 else ROOT.parent
VERSION='2.0'
EXCLUDED={'.git','node_modules','__pycache__','.cache'}

def files():
    for path in sorted(ROOT.rglob('*')):
        if not path.is_file(): continue
        rel=path.relative_to(ROOT)
        if set(rel.parts)&EXCLUDED or rel.parts[0]=='var':continue
        if path.name=='config.local.php' or (path.name.startswith('.env') and path.name!='.env.example'):continue
        if path.suffix in {'.zip','.log','.pyc','.key','.pem','.sql','.sqlite','.db'}:continue
        yield path,rel

def build(directadmin):
    target=OUTPUT/('aram-directadmin-v'+VERSION+'.zip' if directadmin else 'aram-source-v'+VERSION+'.zip')
    payload={}
    for path,rel in files():
        dest=Path('public_html',*rel.parts[1:]) if directadmin and rel.parts[0]=='public' else Path('aram')/rel
        payload[str(dest)]=path.read_bytes()
    for directory in ['var','var/uploads','var/backups','var/sessions','var/clinical']:
        payload['aram/'+directory+'/.gitkeep']=b''
    if directadmin:
        payload['aram/.htaccess']=b'Require all denied\n'
        payload['READ-FIRST.fa.md']=(ROOT/'INSTALL-DIRECTADMIN.fa.md').read_bytes()
    manifest={name:hashlib.sha256(content).hexdigest() for name,content in sorted(payload.items())}
    payload['SHA256SUMS.json']=json.dumps(manifest,ensure_ascii=False,indent=2).encode()
    directories=set()
    for name in payload:
        parent=Path(name).parent
        while str(parent)!='.':directories.add(str(parent));parent=parent.parent
    with zipfile.ZipFile(target,'w',zipfile.ZIP_DEFLATED,compresslevel=8) as archive:
        for name in sorted(directories):
            private=(name=='aram' and directadmin) or name.startswith('aram/var')
            info=zipfile.ZipInfo(name+'/');info.create_system=3
            info.external_attr=((0o40750 if private else 0o40755)<<16)|0x10
            archive.writestr(info,b'')
        for name,content in sorted(payload.items()):
            info=zipfile.ZipInfo(name);info.create_system=3
            info.compress_type=zipfile.ZIP_DEFLATED;info.external_attr=0o100644<<16
            archive.writestr(info,content)
    with zipfile.ZipFile(target) as archive:
        if archive.testzip():raise RuntimeError('Corrupt archive')
        for name,digest in manifest.items():
            if hashlib.sha256(archive.read(name)).hexdigest()!=digest:raise RuntimeError('Hash mismatch: '+name)
    print(str(target)+' ('+str(target.stat().st_size)+' bytes; all CRC/SHA-256 checks passed)')
OUTPUT.mkdir(parents=True,exist_ok=True)
build(False)
build(True)
