#!/usr/bin/env python3
"""Rename the plugin's internal identifiers from the Front Desk era to Scheduling & Enquiries Manager.

Usage: python3 -I tools/rebrand/rename-internal.py REPO_ROOT [--dry-run]
       python3 -I tools/rebrand/rename-internal.py --map < names.txt   (prints the names with the same rules applied)

Idempotent: run it again after merging a branch that still uses the old names and it renames only what is left.
Kept on purpose (see PROTECT): the GitHub repository name, release ZIP names of old versions, the hosted-service wire
contract (X-TZFD-* headers and /api/tzfd/* routes on Titan Central and SuperchargedAt.Work), website URLs on titanzero.io,
and historical records (changelog history, provenance, evidence, fixtures of removed names).
"""
import os, re, subprocess, sys

MAP = len(sys.argv) > 1 and sys.argv[1] == '--map'
ROOT = None if MAP else os.path.abspath(sys.argv[1])
DRY = '--dry-run' in sys.argv

# Files whose text is a historical record or names old releases: paths may move, text stays.
EXCLUDE_TEXT = re.compile(r'^(docs/provenance/|docs/evidence/|docs/PROVENANCE-RECORD\.md$|tests/unit/fixtures/removed-api-3\.0\.128\.txt$|tools/release/.*\.sha256$'
                          r'|tools/rebrand/|[^/]+/includes/class-tzsem-legacy-import\.php$|[^/]+/changelog\.txt$'
                          r'|tests/unit/removed-files-since-3\.0\.128-test\.php$|tests/unit/removed-api-changelog-test\.php$'
                          r'|tests/runtime/upgrade-seed-verify\.php$|tests/runtime/upgrade-from-3\.0\.128\.sh$'
                          r'|tools/release/removed-api-diff\.sh$|tools/release/preservation-check\.sh$|tools/release/multi-location-source-diff\.sh$)')
# readme.txt: only the part before the changelog is current text.
README = re.compile(r'^[^/]+/readme\.txt$')

PROTECT = [
    re.compile(r'Titan-Zero-Trades-Front-Desk'),                       # GitHub repository name
    re.compile(r'WordPress\.org slug `titan-zero-front-desk`'),        # slug assigned to the 2026-10-10 submission
    re.compile(r'(?i)masterleeaus/titan-zero-trades-front-desk'),
    re.compile(r'Titan-zero-front-desk-pro'),                          # former Pro repository
    re.compile(r'titan-zero-trades-front-desk-\d[\w.-]*'),             # old release ZIP and folder names
    re.compile(r'titan-zero-front-desk-\d[\w.-]*'),
    re.compile(r'(?i)\b(?:http_)?x[-_]tzfd[-_][a-z0-9_-]*'),           # wire-contract headers
    re.compile(r'/api/tzfd\b[\w/.-]*'),                                # hosted routes on Central and SuperchargedAt.Work
    re.compile(r'titanzero\.io/frontdesk\w*/?'),                       # live website URLs
    re.compile(r'/frontdeskpro\b'),
    re.compile(r'tz_fd_ai_connector_migration_20261015'),             # read under this name by 3.0.128
]

NEW_SLUG = 'titan-zero-scheduling-enquiries-manager'
RULES = [
    ('titan-zero-trades-front-desk', NEW_SLUG),
    ('titan-zero-front-desk', NEW_SLUG),
    ('titan_zero_trades_front_desk', 'tzsem'),
    ('titan_zero_front_desk', 'tzsem'),
    ('class-tzfd-frontdesk-api', 'class-tzsem-api'),
    ('TitanZeroFrontDesk', 'TitanZeroSchedulingEnquiriesManager'),
    ('titan-front-desk', 'titan-scheduling-enquiries'),
    ('front-desk-agent', 'scheduling-enquiries-agent'),
    ('frontdesk_local', 'scheduling_local'),
    ('TZFDFrontDesk', 'TZSEMScheduling'),
    ('tzfdFrontDesk', 'tzsemScheduling'),
    ('TZFD_FrontDeskPlugin', 'TZSEM_SchedulingPlugin'),
    ('TZFD_FrontDesk', 'TZSEM_API'),  # TZFD_Scheduling (the slot rules class) becomes TZSEM_Scheduling
    ('TZFD_UI_Front_Desk', 'TZSEM_UI_Scheduling'),
    ('TZ_UI_Front_Desk', 'TZ_UI_Scheduling'),
    ('TZ_FrontDesk', 'TZ_Scheduling_Enquiries'),
    ('TZFD_FRONT_DESK', 'TZSEM_SCHEDULING'),
    ('tz_fd_frontdesk', 'tz_sem_scheduling'),
    ('tzfd_front_desk', 'tzsem_scheduling'),
    ('tzfd-frontdesk', 'tzsem-scheduling'),
    ('dex_table_form', 'tzsem_table_form'),
    ('dex_printable_contents', 'tzsem_printable_contents'),
    ('TZFD', 'TZSEM'), ('Tzfd', 'Tzsem'), ('tzfd', 'tzsem'),
    ('TZ_FD', 'TZ_SEM'), ('Tz_Fd', 'Tz_Sem'), ('tz_fd', 'tz_sem'),
    ('FRONT_DESK', 'SCHEDULING'), ('Front_Desk', 'Scheduling'), ('FrontDesk', 'Scheduling'),
    ('front_desk', 'scheduling'), ('front-desk', 'scheduling'), ('frontdesk', 'scheduling'),
]
RULE_RE = re.compile('|'.join(re.escape(a) for a, _ in RULES))
RULE_MAP = dict(RULES)

def rename_text(text):
    keep = []
    def stash(m):
        keep.append(m.group(0)); return '\0K%d\0' % (len(keep) - 1)
    for p in PROTECT:
        text = p.sub(stash, text)
    text = RULE_RE.sub(lambda m: RULE_MAP[m.group(0)], text)
    return re.sub('\0K(\\d+)\0', lambda m: keep[int(m.group(1))], text)

if MAP:
    sys.stdout.write(rename_text(sys.stdin.read()))
    sys.exit(0)

def git(*a):
    return subprocess.run(['git', '-C', ROOT, *a], capture_output=True, text=True, check=True).stdout

files = [f for f in git('ls-files', '-z').split('\0') if f]
text_changes, moves = 0, []
for rel in files:
    path = os.path.join(ROOT, rel)
    if os.path.islink(path) or not os.path.isfile(path):
        continue
    if not EXCLUDE_TEXT.search(rel):
        data = open(path, 'rb').read()
        if b'\0' not in data:
            try:
                text = data.decode('utf-8')
            except UnicodeDecodeError:
                text = None
            if text is not None:
                if README.search(rel) and '== Changelog ==' in text:
                    head, tail = text.split('== Changelog ==', 1)
                    new = rename_text(head) + '== Changelog ==' + tail
                else:
                    new = rename_text(text)
                if new != text:
                    text_changes += 1
                    if not DRY:
                        open(path, 'w', encoding='utf-8', newline='').write(new)
    new_rel = rename_text(rel)
    if new_rel != rel:
        moves.append((rel, new_rel))

for old, new in moves:
    if not DRY:
        os.makedirs(os.path.dirname(os.path.join(ROOT, new)) or ROOT, exist_ok=True)
        git('mv', '-k', old, new)
print(f'text files changed: {text_changes}; paths moved: {len(moves)}' + (' (dry run)' if DRY else ''))
