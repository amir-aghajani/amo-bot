[فارسی](fa/Releasing.md)

# Releasing

A release is one zip a shop owner uploads to their host — the app, its PHP packages without the development ones, the
built panels and mini app, the release key and an empty `storage/`, and nothing a running shop does not read (no tests, no panel
sources, no `node_modules`, no `config.php`, no logs, no `docs/`) — and, beside it, `release.json`, its manifest, signed:
the shops' updater installs a release only when the key built into them signed its manifest
([Upgrading](Upgrading.md#from-the-panel)).

## The version

`App\Core\Application::VERSION` is the version. The installer records it in `storage/installed.lock`, and every update
moves it: the database's upgrades start from there. A release that changes `database/schema.php` ships the same change
as `database/upgrades/<its version>.php` ([Database](Database.md)).

## PHP security releases

When PHP announces a security release (php.net's news, the php-src security advisories), the next release raises
`App\Support\PhpVersion::MINIMUMS` to each branch's fixed release, names the holes in its comment, and writes the same
into `composer.json`: `php` is `PhpVersion::composer()` (`~8.3.36 || ~8.4.27 || >=8.5.12`) and `config.platform.php`
the oldest branch's release, so the packages are chosen for it. `PhpVersionTest` holds them together, and
`scripts/release.php` refuses a `composer.json` that names another PHP. A branch PHP no longer supports leaves the list.
CI's PHP versions (`.github/workflows/ci.yml`) must be branches of the list.

`scripts/release.php` writes the list into `release.json` as `php_minimums`, beside `php` — the oldest release, the
one thing an updater before 0.7.1 reads: such a shop refuses a PHP older than it alone.

## The signing key

Releases are signed with an Ed25519 key. Its public half is `resources/release-key.pub`, which every release carries and
every shop checks the next release with; its secret half is the repository's secret `RELEASE_SIGNING_KEY`, which the
release signs with, and yours, offline. Make the pair once:

```bash
php -d extension=sodium scripts/release-key.php ~/amobot-release.key
```

It writes the public key into `resources/release-key.pub` (commit it) and the secret one, in base64, to the file named
— outside the repository, never printed. Then:

1. make the file's content the repository's secret `RELEASE_SIGNING_KEY` (GitHub › Settings › Secrets and variables ›
   Actions, or `gh secret set RELEASE_SIGNING_KEY < ~/amobot-release.key`);
2. keep a copy offline (a password manager, an encrypted drive) and delete the file here.

A shop trusts the key of the release it runs. A new key (`--rotate`, after a key is lost or on purpose) reaches the shops
only through a release signed with the key they trust and carrying the new one: sign that release with the old key —
the workflow checks the signature against the last release's key — and switch the secret to the new key for the
releases after it. A key lost is a new one every shop is handed by an update by hand.

## Building the zip

```bash
php scripts/release.php              # pnpm build first, then build/amobot-<version>.zip and build/release.json
php scripts/release.php --no-build   # use the panels already built in public/
php scripts/release.php --composer="php /path/to/composer.phar"
```

It builds the panels, copies what runs — `app`, `bin`, `bootstrap`, `config`, `database`, `public` with the built
panels and mini app, `routes`, `resources/assets` and `resources/release-key.pub`, the root `.htaccess`, `composer.json` and `composer.lock`,
`LICENSE` and `README.md` —, makes an empty `storage/` (its `cache`, `logs`, `sessions`, `updates` and `uploads`
folders and its deny-all `.htaccess`), runs `composer install --no-dev --optimize-autoloader --classmap-authoritative`,
gives `vendor/` and `resources/` a deny-all `.htaccess` of their own (for a host where the project sits in the web
root), and writes `build/amobot-<version>.zip`, printing its sha256. Then `build/release.json`: the version, the zip's
name, size and sha256, the oldest PHP and the extensions `composer.json` requires, and the app's top-level paths the
release replaces, in the order the shops swap them (`Manifest::inSwapOrder()`: `public/` first, so a swap a host cuts
short is finished by the new version's `index.php`). With `RELEASE_SIGNING_KEY` in its environment (the key is read before anything runs and taken out of
the environment, so neither `pnpm build` nor composer inherits it) it signs it — once the signature verifies with the key
the shops trust (`resources/release-key.pub`, or `--trusted-key=<file>`) — into `build/release.json.sig`; without the key
the release is unsigned, and no shop updates itself to it.

It needs Composer (a `composer.phar` on the PATH is run with this PHP) and pnpm, either PHP's zip extension or a `tar`
that writes zips (Windows 10+, macOS) or `zip` (Linux), and, to sign, PHP's sodium extension.

## Publishing it

A release makes itself, once its commit is pushed to `main` and the checks have passed on it: nobody pushes a tag, and
nothing but a push to `main` ever releases — no pull request, no other branch.

1. In [Releases](Releases.md) (`docs/Releases.md`, the source of the release notes), rename the `## Unreleased` heading
   to the version's (`## Version 1.2.3`) and start a new, empty `## Unreleased` above it. Then bring its Persian
   translation, `docs/fa/Releases.md`, up to date: translate what the version's section gained since the Persian page
   was last updated, rename its `## در دست ساخت` heading to `## نسخه 1.2.3`, and start a new, empty `## در دست ساخت`
   above it. The release reads the English page only; `VersionTest` holds every translation to the same sections.
2. Set the version in its two places, `Application::VERSION` and `info.version` of `resources/api/openapi.yaml`
   (`VersionTest` holds them together), and name the version's database upgrade after it, if it has one
   ([the version](#the-version)). Then make what is generated from them again: `php scripts/docs.php` and
   `pnpm api:types`.
3. Run what CI will ([Development](Development.md#the-checks)): `composer check`,
   `php scripts/docs.php --check --require-translations` and `pnpm check`. Commit, and push `main`.

That commit is the release. One workflow does it all (`.github/workflows/ci.yml`): its run of that push first checks
the commit, on every PHP version, and then — in the same run, and for a push to `main` alone — releases it when two
things hold: `docs/Releases.md` has the section of its `Application::VERSION` (`## Version 1.2.3`), and no tag `v1.2.3`
is there yet. Then it:

1. takes the version's notes from `docs/Releases.md` and checks that the signing secret is set — no unsigned release is
   ever published;
2. builds the panels and the mini app (`pnpm build`), in a step the signing key is no part of;
3. builds and signs the release with `scripts/release.php --no-build`, the key the shops trust now taken from the last
   release's tag;
4. publishes the GitHub release `v1.2.3`: the zip, `release.json` and `release.json.sig`, GitHub making the tag with
   it, on the commit the checks passed on. Its notes are the version's section of [Releases](Releases.md), its relative
   links turned into links to the pages as the tag has them (`https://github.com/<owner>/<repo>/blob/v1.2.3/docs/…`),
   since relative ones would lead nowhere there.

A commit whose notes are still under `## Unreleased`, or whose version is out already, releases nothing: the run says
which in a notice (Actions › CI › the run) and ends, its last job skipped. So what is pushed to `main` while a version
is being made is only checked; the heading is the switch. A tag pushed by hand starts nothing, and its version then
counts as out. A pull request's run, and a fork's, stop after the checks.

Publishing is the run's last step, and the one that makes the tag: a run that failed before it left neither a release
nor a tag. When what failed was outside the code (GitHub itself, a download), run it again from where it stopped
(Actions › CI › the run › *Re-run failed jobs*). Otherwise fix `main`: the run of the new commit releases it. GitHub
lets a run make the tag on a commit that changes a workflow's file only while that commit is the tip of `main`: pushed
over meanwhile, such a release is refused, and the run of the newer commit makes it. Once it is out, look at the
release's page — the three files, the notes and their links — and at a shop's «تنظیمات پنل › به‌روزرسانی» › «بررسی
دوباره»; the other shops see it at their next check, once a day by default. A release that is out is never replaced:
what is wrong with it is mended by the next version.

Every pull request to `main` runs the same checks on PHP 8.3–8.5 and builds the panels ([Testing](Testing.md#ci)).
