# Release build verification

How to build and verify the installable Free plugin ZIP for `titan-zero-scheduling-enquiries-manager`
(WordPress.org plugin name: Scheduling & Enquiries Manager). This document records the
verification steps; it does not cut a release.

## Build

```bash
bash scripts/build-package.sh [OUT_DIR]
```

Outputs (default `dist/`, git-ignored):

- `titan-zero-scheduling-enquiries-manager-<version>.zip`
- `titan-zero-scheduling-enquiries-manager-<version>.zip.sha256`
- `SHA256SUMS.txt` (per-file manifest of the packaged tree)

The script reads `Version:` from the main plugin header, copies the plugin folder while
honouring `scripts/package-excludes.txt`, runs `php -l` on the staged tree, and writes the
archive with `tools/release/build-zip.sh`, the builder CI installs, browser-tests and
Plugin-Checks. Both scripts honour the same excludes, set every mtime to `SOURCE_DATE_EPOCH`
(default 2026-01-01T00:00:00Z, so the hash depends only on the plugin files) and zip with
sorted entries and `zip -X -D`, so they give the same archive byte for byte.
`tests/release/reproducible-build-check.sh` checks this in CI. At historical verified main `3344334` (2026-12-24) both gave
sha256 `42210e9f17d07787d4d7407a0234b0e8798d5ace23734ff58a2dc624ca806b6f` (827 files); at `6a3cb6c` it was
`8763613973d894326b29e766b10383b041b4b3569d18c05badbccedbfc24f60f`. The hash changes with every plugin change, so
take the current one from the clean-install job of the run being released.

On exact portal-security candidate `66b42e23` (merged as `eff5aef`) [Tests 51553256764](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51553256764), both the clean-install and Plugin Check jobs recorded `dfd57551dbe700091ec88842e90adf606b031c3c4c2837c989d107f025d6f73b`; this is also historical evidence once the provenance changes alter the plugin. Rebuild and re-pin exact final expanded acceptance.

The subsequent exact serializer/provenance candidate `3683fcdb` merged as `c0826f89` without a file difference.
Its [Tests run 51559033015](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51559033015)
clean-install job and [Smart setup browser run 51559033000](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51559033000)
both recorded ZIP SHA-256 `ad93887be82d7b1bee78697dbc96b3b2d127466dc6efa21acf3c33a26b0d5e78`.
This too is historical once the disclosure/build normalization candidate changes plugin files.

The #683 follow-up normalizes UTC inside the shared ZIP builder. The previously verified Free package
from repository main `8ff33bf4734b13c65b2e83940f77ca86b6d68a80` is SHA-256
`c821dafb3ea3ef58e92b489fcd4383860427a85a3ccd0bc5675ab2266693f2f1` (828 members).
The separate test-only head `caa16cc34501a016a5c843c9106494feb42c74ae` differs by nine test/CI paths,
not packaged plugin files. [Tests 51564687778](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778)
passed 22/22; the [cross-timezone/wrapper check](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317101),
[Plugin Check](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317031)
and [expanded fresh/upgraded installed ZIP acceptance](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317156)
all identify the same archive. UTC and Australia/Melbourne caller builds and the documented wrapper matched;
Plugin Check reported 0 errors/0 warnings. The separate [installed connected Free diagnostic #477](https://github.com/Masterleeaus/Titan-Zero/actions/runs/51571337490/job/159390532096)
then rebuilt and installed the same exact ZIP against native repository main `5390aac563831475b65c6ecffa83a4ef0a3989b3`;
its test-only head `095ca37d235abca730406ca70eb9ba0bf2b7d579` passed the signed Free connected booking,
lost-response recovery and post-disconnect local workflows. This is disposable repository-level standalone and
connected Free evidence, not native-wide release, live deployment, paid sales or WordPress.org approval.
This connected result is historical for the c821 archive. Rebuild and re-pin if either relevant source changes.

### Current standalone and connected Free package (updated operator readme)

Repository source `1e5cfc5fe1f4757bf82b1143de090b76dec7397e`, exact plugin tree `2f02a16ec717e832b59e0f1af58539d3d26d5243`, ZIP SHA-256
`8cf0ab5882f2890af5b283a00218593470ea0d2ff51279270fffcc773622375b`. The packaged readme clarifies tested controlled 3.0.128 migration,
not an automatic cross-slug update, and links the private photo-storage operator prerequisites. It does not
change the plugin version, runtime or the approved consent/paid disclosures. The exact test-only head
`7e4060ac9a2235de66d74fb4feb64b6854b2574c` preserves that plugin tree and adds the actual local Answer Box browser check.
[Tests 51576921048](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048)
passed 22/22; the [fresh and upgraded expanded job 159410599326](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048/job/159410599326)
and [Plugin Check job 159410599343](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048/job/159410599343)
printed the same exact ZIP; Plugin Check reported 0 errors/0 warnings. Both cloned installations passed with 20 measured
phases reporting zero external attempts each, 47 screens/0 findings each, actual local Answer Box and no-JavaScript setup,
zero PHP diagnostics, unchanged source databases and 478/0/0 upgrade/rollback checks. See the readiness appendix.
The prior cross-timezone builder proof remains historical evidence for the unchanged normalization mechanism;
the [current installed connected Free diagnostic #477](https://github.com/Masterleeaus/Titan-Zero/actions/runs/51581508237/job/159424423341) rebuilt and installed the same exact ZIP
against native repository main `f6d98dbd49071e4dc023415ce85201f564310590` and diagnostic `9f6747cd43bc58873eabd0a63ffe9d98288f9354`. It passed actual signed Free pairing,
reviewed mapping, lost-response recovery and post-disconnect local workflows. These were the current source refs when verified.
The measured PHP/browser fixture used scoped loopback OS controls and the native Node writer a loopback fetch guard.
No release, production deployment, paid activation or WordPress.org approval is claimed.

## Verification steps

1. **Reproducibility.** Build twice into two empty directories and compare the archive
   hashes. Expected: identical SHA-256.
2. **Checkout-time independence.** Touch every file in the plugin folder to the current
   time, rebuild, and compare the hash again. Expected: identical SHA-256, because mtimes
   are normalised.
3. **Archive integrity.** `unzip -t <zip>` must report `No errors detected`.
4. **Dev-file scan.** Use `scripts/package-excludes.txt` and the reproducible-build
   regression as the authoritative exclusion checks. Reject repository-level tests, CI,
   scripts and docs, development dependency directories, maps/backups/logs and nested archives.
   Do not remove intentional shipped source/build inputs in `js/src/`: readable source,
   `README.md`, the locked package metadata and the deterministic build script are needed to
   explain and reproduce the public bundle. These are not executed by WordPress; build-tool
   dependencies such as `node_modules/` are excluded. Keep licensing and provenance notices.
5. **Folder name.** Every entry must sit under a single top-level folder equal to the
   slug `titan-zero-scheduling-enquiries-manager`.
6. **Install-from-ZIP header.** Extract `titan-zero-scheduling-enquiries-manager/titan-zero-scheduling-enquiries-manager.php`
   and confirm the header block (Plugin Name, Version, Requires at least, Requires PHP,
   License, Text Domain). `readme.txt` must carry a `Stable tag` equal to the header
   `Version`.
7. **PHP syntax.** Extract the ZIP and run `php -l` on every `*.php` file.

## Results (main at 40928a2, plugin version 3.0.128)

| Check | Result |
|---|---|
| Two builds, archive SHA-256 | Identical: `894a9eac58427bb939790b2dfe5704cc5758946deda9a9ecdb006647ad68a2ea` |
| Build after mtime reset | Identical hash (same value as above) |
| `SHA256SUMS.txt` across two builds | Identical |
| `unzip -t` | No errors detected (756 entries) |
| Top-level folder | All 756 entries under `titan-zero-scheduling-enquiries-manager/` |
| Tests, scripts, docs, `.git*`, CI config, composer/phpunit/phpcs files, maps, backups | Not present |
| Main header and `readme.txt` stable tag | Both `3.0.128`; Text Domain matches slug |
| `php -l` on extracted PHP | 266 files, 0 failures |

## Intentional packaging contents

- `js/src/package.json`, `js/src/package-lock.json`, `js/src/build-tzsemform-public.js`,
  `js/src/README.md` and readable public bundle source intentionally ship to support source
  review and reproducible rebuilding. They do not load build-tool dependencies at runtime.
- `LICENSE.txt`, `changelog.txt`, `UPSTREAM.txt`, `INHERITED-FILE-CHANGES.txt` and
  `THIRD-PARTY-NOTICES.txt` are intentional release contents, not stray development files.
  The earlier packaging finding about these files is superseded by this explicit distinction.

## Before a release

- Confirm the intended release version, `Version:`, `TZSEM_VERSION`, `Stable tag`
  and changelog agree. A version change is a release decision, not an automatic build step.
- Rebuild and repeat steps 1 to 7 on the release commit.
- Record the archive SHA-256 in the release notes.
