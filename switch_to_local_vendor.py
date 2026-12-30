#!/usr/bin/env python3
"""
Surgical, idempotent script to switch resources/app.html and resources/admin.html
from external CDNs to local /vendor/* assets.

Run ONLY AFTER public/vendor/ has been deployed and verified live at:
  https://pansgol.ir/vendor/tailwindcss.js
  https://pansgol.ir/vendor/axios.min.js
  https://pansgol.ir/vendor/alpine.min.js
  https://pansgol.ir/vendor/vazirmatn/vazirmatn.css
"""
from pathlib import Path
import re
import sys

TARGETS = [
    Path('resources/app.html'),
    Path('resources/admin.html'),
]

FORBIDDEN_HOSTS = [
    'cdn.tailwindcss.com',
    'unpkg.com',
    'cdn.jsdelivr.net',
    'fonts.googleapis.com',
    'fonts.gstatic.com',
]

REPLACEMENTS = [
    # Remove Google Fonts preconnect hints if present
    (r'\s*<link\b[^>]*rel=["\']preconnect["\'][^>]*fonts\.(?:googleapis|gstatic)\.com[^>]*>', ''),
    # Replace Vazirmatn Google Fonts stylesheet
    (r'<link\b[^>]*href=["\']https://fonts\.googleapis\.com/css2\?family=Vazirmatn[^"\']*["\'][^>]*>',
     '<link href="/vendor/vazirmatn/vazirmatn.css" rel="stylesheet">'),
    # Replace Tailwind Play CDN 3.4.17
    (r'<script\b[^>]*src=["\']https://cdn\.tailwindcss\.com/3\.4\.17["\'][^>]*></script>',
     '<script src="/vendor/tailwindcss.js"></script>'),
    # Replace Axios 1.7.9
    (r'<script\b[^>]*src=["\']https://cdn\.jsdelivr\.net/npm/axios@1\.7\.9/dist/axios\.min\.js["\'][^>]*></script>',
     '<script src="/vendor/axios.min.js"></script>'),
    # Replace Alpine.js 3.14.1 (preserving defer)
    (r'<script\b[^>]*defer[^>]*src=["\']https://cdn\.jsdelivr\.net/npm/alpinejs@3\.14\.1/dist/cdn\.min\.js["\'][^>]*></script>',
     '<script defer src="/vendor/alpine.min.js"></script>'),
]

def patch_file(path: Path) -> None:
    if not path.exists():
        print(f'ERROR: {path} not found. Run from repo root (C:\\xampp\\htdocs\\pansgol).', file=sys.stderr)
        sys.exit(1)

    orig = path.read_text(encoding='utf-8')
    updated = orig
    changed_rules = 0
    for pattern, repl in REPLACEMENTS:
        updated, count = re.subn(pattern, repl, updated, flags=re.I)
        changed_rules += count

    # Verify required local tags are present
    required = [
        '/vendor/vazirmatn/vazirmatn.css',
        '/vendor/tailwindcss.js',
        '/vendor/axios.min.js',
        '/vendor/alpine.min.js',
    ]
    for req in required:
        if req not in updated:
            print(f'ERROR: Missing expected local asset tag {req} in {path}', file=sys.stderr)
            sys.exit(1)

    # Confirm zero leftover external CDN references
    leftover = [h for h in FORBIDDEN_HOSTS if h in updated]
    if leftover:
        print(f'ERROR: Leftover external CDN reference(s) in {path}: {leftover}', file=sys.stderr)
        sys.exit(1)

    if updated != orig:
        path.write_text(updated, encoding='utf-8')
        print(f'UPDATED {path} ({changed_rules} CDN tag(s) switched to local /vendor/*)')
    else:
        print(f'OK (already local): {path}')

if __name__ == '__main__':
    for target in TARGETS:
        patch_file(target)
    print('All HTML files now use 100% local /vendor/* assets with zero external CDN URLs.')
