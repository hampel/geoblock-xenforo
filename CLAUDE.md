# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Scope

This is one XenForo add-on — `Hampel/Geoblock`, "Geoblock Registrations". It sits at
`src/addons/Hampel/Geoblock/` inside a XenForo install and is its own git repository; the
install around it is not.

Where the install has an `AGENTS.md` at its root, read it first — it carries the XF conventions,
the `_output`/`_data` boundary, the `cmd.php` command signatures and the per-add-on git layout.
This file covers only what is specific to Geoblock.

## Commands

Run from this directory — it is the git repo, so `git`, `composer` and `vendor/bin/phpunit` all
act on the right thing. `cmd.php` resolves the install from its own location rather than the
working directory, so the relative path below works unchanged.

```bash
composer install                                  # first time; vendor/ is gitignored
vendor/bin/phpunit                                # whole suite
vendor/bin/phpunit --filter SubcontainerTest      # one test class
vendor/bin/phpunit tests/Unit/IpGeoTest.php       # one file

php ../../../../cmd.php xf-dev:import --addon=Hampel/Geoblock
php ../../../../cmd.php xf-addon:export Hampel/Geoblock
php ../../../../cmd.php xf-addon:build-release Hampel/Geoblock

php ../../../../cmd.php geoblock:config             # settings, and never the license key
php ../../../../cmd.php geoblock:validate           # whether a lookup and a decision would work
php ../../../../cmd.php geoblock:update-database    # download the database now
```

`validate` exits 1 for a failure and 0 for a warning, with `--strict` turning a warning into 2 —
the shared contract, which is **not** the monitoring-plugin numbering. `xenforo-addon-validate` is
the authority; `Cli/RendersReport.php` is a copy of `Hampel/Monolog`'s with only the namespace
changed, so **fix that add-on's and take it again rather than improving this copy**.

**`validate` also accepts `--unattended`, and it does nothing here.** This command sends nothing —
the proof lookup goes to the reader directly rather than through `getIpGeo()`, which would write
to both caches — so there is nothing for the flag to skip, and it must not change a single row of
the report. It is declared because `validate --strict --unattended` is one command line a monitor
runs against every add-on, and a command missing the option fails that line on an unknown option
instead of running its checks. Do not remove it on the grounds that it is unused; two tests pin
both the acceptance and the no-op.

`build.json` runs `composer install --no-dev` into the build output, then removes `phpunit.xml`,
`tests/`, `TESTING.md` and both Claude files before moving every remaining root `*.md` up to the
zip root. **The `rm` line has to stay before the `mv`** — after it, the files it names have
already been renamed and `rm -f` reports nothing.

## The PHP floor, and why `composer.json` looks contradictory

The declared floor is **7.4**, in three places that must agree: `addon.json` `require.php`,
`composer.json` `require.php`, and the README. **It is set by this add-on's own syntax, not by its
dependencies** — `Cli/RendersReport.php` has four typed properties, which arrived in 7.4. The
runtime packages only want `>=7.2`, so reading the dependency tree gives the wrong answer.

**The XF floor implies nothing about the PHP floor, in either direction.** XenForo 2.3.12 itself
requires only PHP 7.2 — `Install/Helper.php:72` and `:274`, and `_upgrader/requirements.json` — so
raising `require.XF` would not have raised this, and an add-on on a 2.3-only floor that takes the
trait is exposed by exactly the same mechanism. The two requirements are independent and both have
to be declared.

**That the three declarations agree with each other proves nothing.** It was checked and recorded
as clean while all three said 7.2 and the trait had needed 7.4 since the day it was copied in: the
check compared the declarations and never compared any of them to the code. **The check that
answers it is `php -l` over the shipped tree at the declared floor**, which `TESTING.md` carries.

**Below the floor this fails as a dead `cmd.php` for the whole forum, not as a broken add-on.**
`Runner::registerCommands()` walks every add-on's `Cli/Command` directory and calls
`class_exists()` on what it finds — before the first try/catch and before the app exists. All three
commands `use RendersReport`, so an unparseable trait throws a ParseError out of the autoloader
that nothing catches, taking out every add-on's commands and XenForo's own, with no server error
log row because there is no app yet to write one. The forum keeps serving pages, so nothing points
here. Same ordering in 2.2's runner and 2.3's.

So **raising the floor is the fix, never de-typing the copy.** The trait is `Hampel/Monolog`'s with
the namespace changed, that add-on declares 7.4 for the same reason, and a local divergence here
would be lost the next time the copy is taken again.

`config.platform.php` is **8.3**, and that is deliberately *not* the floor. Composer applies the
platform pin to dev dependencies as well as runtime ones, and the test toolchain
(`hampel/xenforo-test-framework ^5.0`, PHPUnit 12) requires 8.3. Pinning to the floor does not
merely downgrade the tooling — the solve fails outright.

The cost of that is real: the solve can select **runtime** packages above the declared floor, and
they ship, and the gap the pin opens is now more than a full major version wide.
`maxmind/web-service-common` is pinned to `^0.9.0` for exactly this reason — 0.11 requires PHP
8.1, arrives transitively through `geoip2/geoip2`, and would land in the release zip of an add-on
claiming 7.4. Raising the floor from 7.2 to 7.4 did not release that pin and does not.

**`league/flysystem-memory` is capped at `^1.0` by XenForo, not by choice, and the lock does not
describe what runs.** XF 2.3.12 ships `league/flysystem` 1.0.70 in `src/vendor/`, and core's
autoloader is registered first, so core's copy wins every `League\Flysystem\*` class. The add-on's
own lock resolves 1.1.10 — measured, and it never loads; only `MemoryAdapter`, which core does not
ship, comes from the add-on's tree. It works because the adapter needs nothing beyond flysystem 1.x
interfaces. So moving the adapter to 3.x would pair it with a flysystem it never gets, and
`composer outdated` reporting that major as available is not an invitation.

So after any `composer update`, check that the shipped tree still matches what the add-on
promises — the `packages` array in `composer.lock`, not `packages-dev`, which never ships. The
command is in `TESTING.md`.

## Two unrelated things called "test"

The single most confusing thing in this repo:

- **`Test/`** (capital T, `Hampel\Geoblock\Test\*`) — **not** PHPUnit. These are the interactive
  diagnostic tools on the ACP *Checks and Tests* page. `AbstractTest` subclasses implement `run()`
  and accumulate `$messages`; they are constructed through the `geoblock.test` container factory
  registered in `Listener::appAdminSetup()`, which maps a short name to `\Hampel\Geoblock\Test\%s`
  and injects the `XF\App` as the first constructor argument.
- **`tests/`** (lowercase) — the PHPUnit suite, bootstrapped by `hampel/xenforo-test-framework`.

`Test/IsoDeciderTest::decider()` reimplements the block/moderate decision so an admin can probe a
country code without a live registration. **It is a second copy of the live logic** — the real
decisions are in `Spam\Checker\Geoblock::check()` and `XF\Service\User\Registration::geoblockCheckEu()`.
Change the policy in one and the other silently disagrees; update all three together.

## Lookup pipeline

Everything funnels through `SubContainer\Maxmind::getIpGeo($ip, $bypassCache = false)`, registered
as the `geoblock` sub-container in `Listener::appSetup()`. Order matters:

1. **Test mode** (`Option\TestMode`) short-circuits to a canned `IpGeo('10.0.0.1', 'XX', 'Test Mode')`.
2. `Repository\GeoIp::checkPrivateOrReserved()` — invalid IPs get iso `??`/`geoblock_invalid_address`;
   private/reserved ranges get `??`/`geoblock_private_or_reserved`. A **valid, routable** IP returns
   `null` here, which is the "keep going" signal.
3. Request-scoped in-memory cache (`$lookupCache` array on the repository).
4. DB cache — `xf_geoblock_cache`, via `Finder\GeoIp::getGeoIp()`.
5. The MaxMind `.mmdb` reader, but only `if ($this->isConfigured())`. A hit writes back to both caches.

Returning `null` means "we could not decide" and every caller treats that as **allow**.

**`isConfigured()` asks whether there is a database, not whether there is a license key**, and that
distinction is load-bearing: it gates the spam provider registration, step 5 above, and the ACP
diagnostics. The key is what *downloads* the database — `updateDatabase()` checks it there — so
requiring it to look anything up made the add-on inert on any forum holding a database it did not
download itself. Before 1.5.0 nothing could reach that state; the option to manage updates
externally creates it. `SubcontainerTest` pins both directions.

**`getIpGeo()` takes a dotted-quad string, never packed binary**, and the pipeline converts at the
database boundary itself — `Finder\GeoIp::getGeoIp()` and `Entity\GeoIp::verifyIp()` each call
`XF\Util\Ip::convertIpStringToBinary()` for the `varbinary(16)` column. A caller that converts
first gets no error: `checkPrivateOrReserved()` fails `filter_var()` on the raw bytes and returns
iso `??` at step 2, before any lookup, so the result looks like an ordinary undecidable address.
`geoblockCheckEu()` did exactly that from 2019 until 1.4.0, which made `isInEu()` false for every
address on earth and EU blocking a no-op in all eleven releases. `tests/Unit/RegistrationEuTest.php`
pins the contract.

`IpGeo` is a plain immutable value object (not an entity) and is the only currency between layers.
`IpGeo::newFromModel()` degrades through `country` → `registeredCountry` → continent-only (iso `01`,
"Anonymous Proxy") → `00` "Other Country", so the reader never throws for a thin record.

`Entity\GeoIp` stores `ip` as `varbinary(16)`, converting via `XF\Util\Ip` in both a `verifyIp()`
setter and an `getIp()` getter — never assign a dotted-quad to `ip` expecting it to round-trip
without going through the entity.

## Two block paths, and why

- **Denied / approved country lists** run as a XenForo **spam provider** (`Spam\Checker\Geoblock`),
  registered from `Listener::spamUserProviders()` — and only when `Maxmind::isConfigured()` is true,
  so an unconfigured install adds no provider at all. A provider can `logDecision('denied')` and XF
  handles the rest.
- **EU blocking** cannot go there, because it needs to reject a user outright. It lives in the
  `XF\Service\User\Registration` class extension, in `geoblockCheckEu()` called after
  `parent::checkForSpam()`. It bails if the user is already `rejected`, then calls
  `$user->rejectUser()` and writes its own decision under the type `Geoblock-EU`.

Approved list wins over everything, including EU.

## Options are wrapped, always

Every option has a class in `Option/` and business logic reads it there — `Denied::inList($iso)`,
`RejectEu::isEnabled()`, `DatabasePath::getCanonicalPath()` — never `\XF::options()->geoblockX`
inline. `Option\Helper` normalises the comma/whitespace country-code lists (uppercase, sorted) on
save and splits them on read. `DatabasePath` is the one that matters: it yields both a canonical
filesystem path (for the `GeoIp2\Database\Reader`, which needs a real path) and an
`internal-data://` abstracted path (for `$app->fs()`), and the tests swap both.

## MaxMind database updates

`Maxmind\DatabaseExtractor` downloads `GeoLite2-Country.tar.gz`, extracts it with `PharData`, and
moves the `.mmdb` into `internal_data/` via the abstracted filesystem. Two things bite:

- It calls `stream_wrapper_restore('phar')` first, because XenForo unregisters the phar wrapper.
  The `phar` extension is a declared requirement in `addon.json` for this reason.
- `recurseArchive()` descends one directory level to find the `.mmdb` inside the dated folder
  MaxMind ships.

### Two download endpoints, and the account id is what chooses between them

**`Option\AccountId` selects MaxMind's current endpoint; an empty one keeps the legacy URL, which
still works.** The legacy URL carries the licence key as a query parameter and is what every
release before 1.7.0 used; MaxMind continues to serve it, measured 2026-10-20, where an
unauthenticated request answers 401 *Invalid license key* rather than 404. So the fallback is a
working path and not a broken one, which is the whole reason the option could be added without
breaking an installed forum: nothing has to be configured on upgrade day.
`SubContainer\Maxmind::usesAuthenticatedDownload()` is the single place that decides, and
`geoblock:validate` warns while a forum is on the older endpoint. Both endpoints need the licence
key.

**The authenticated path goes through the TRUSTED reader, and that is the opposite of what it looks
like.** MaxMind answers with a 302 to a presigned storage URL on another host, and the
`Authorization` header must not follow it there:

- `clientUntrusted` is built with `allow_redirects => false` (`SubContainer/Http.php:21`) and
  `Reader::requestUntrusted()` forces it again per request (`Reader.php:100`), so **XenForo follows
  the redirect itself**, in a loop that sets `$url = $location` and re-requests with `$options`
  unchanged (`Reader.php:200-206`) — credentials included.
- `client` carries no such override, so Guzzle's own `RedirectMiddleware` runs, and it removes
  `Authorization` and `Cookie` on a cross-origin hop — `RedirectMiddleware.php:219-223`, and
  `Psr7\UriComparator::isCrossOrigin()` counts a change of scheme as cross-origin too, so an
  https-to-http downgrade is covered without our asking for it.

So the protection is Guzzle's rather than ours, which is why
`test_credentials_do_not_follow_the_redirect_to_another_host` exists: the design rests on a
middleware nothing here controls. **What it costs is `getUntrusted()`'s SSRF protection**, and that
is acceptable only because the host is a constant in `DatabaseExtractor` and never user input. Do
not move the authenticated download back to `getUntrusted()` to recover it.

**An HTTP error status is a failure, since 1.7.0.** The reader reports only transport failures
through `$error` and hands everything else back, so a 401 used to count as a successful download and
surface later as `PharData` being unable to read the error body — a message naming neither the
status nor the reason. `checkResponse()` reads the status and quotes MaxMind's own plain-text line,
which is the only thing that says which of the two credentials is wrong.

**`Option\AutoUpdate` gates the weekly task, and turning it off has to stay silent.** With updates
managed externally there is no license key to find, so `updateDatabase()` would log one as missing
every week for a configuration somebody chose — `Cron\UpdateDatabase` returns before calling it.
What replaces that signal is `geoblock:validate`'s age check, which reports however the database is
updated; without it the option would trade a loud failure for a silent one, which is worse, because
a stale database answers confidently.

Triggered weekly by `Cron\UpdateDatabase`, and manually from ACP *Tools → Update MaxMind Database*
(`XF\Admin\Controller\Tools::actionHampelGeoblockUpdateMaxmind`). `Cron\CleanUp` prunes cache rows
older than `Option\CacheExpiry` days — note the entry and method are named "daily" but
`_output/cron_entries/geoblockDailyCleanup.json` actually runs it on the last day of each month.

## Tests

`tests/TestCase.php` sets `$addonsToLoad = ['Hampel/Geoblock']`, so the suite boots a real XF app
with only this add-on active.

**`hampel/xenforo-test-framework` is constrained to `^5.0` for a reason — do not relax it to reach
an older PHP.** With `$addonsToLoad` set, every release before 4.3.2 built its isolated extension
map from the raw `from_class` spelling, while XF 2.3 keys its own map on `XF::getClassForAlias()`.
Both of this add-on's extensions are registered on pre-2.3 names, which the `2020070` floor
requires, so on an older framework **neither is applied inside the suite** and a test of either
silently exercises XenForo's class instead. Nothing reports it; the suite is green either way. The
one-line check, which belongs in any test that covers an extension:

```php
$this->assertInstanceOf(
    \Hampel\Geoblock\XF\Service\User\Registration::class,
    $this->app->service(\XF\Service\User\Registration::class)
);
``` The framework's helpers do the heavy lifting: `mockRepository()`,
`swap()` (used to replace `database.canonical`/`database.abstracted` inside the sub-container),
`setOption()`, `fakesErrors()` + `assertExceptionLogged()`, `expectPhrase()`.

`tests/mock/country.mmdb` is a real cut-down MaxMind database — `mockMmdb()` points the reader at
it and mounts it as a `mock://` filesystem, so lookups for `8.8.8.8` exercise the genuine reader
with no network. The `*-country.json` fixtures feed `IpGeo::newFromModel()` directly.

`tests/mock/GeoLite2-Country.tar.gz` and `GeoLite2-NoDatabase.tar.gz` are pre-built archives, not
built at run time: `PharData` would otherwise need the phar wrapper restored a second time in the
same process, which emits a notice.

`DatabaseExtractorTest` is the awkward one. Its class docblock records why — there are two download
paths on two different clients, so each test has to fake the right one (`fakesHttp($r, true)` for
the legacy path through `getUntrusted()`, `fakesHttp($r)` for the authenticated path through the
trusted reader, and a test that fakes the other one makes a real request); `getUntrusted()`
validates the URL before the client is reached, so `setLegacyPrefix()` has to name a host that
passes; and both save through Guzzle's `sink`, which `fakesHttp()` honours and `fakesHttpByUrl()`
silently does not. It also extracts to a real path and reads back through `internal-data://`, so
`swapFs('internal-data')` breaks it; the tests use the real filesystem under a namespaced directory
and clean up in `tearDown`.

`GeoIpCacheTest` uses `UsesDatabaseTransactions` against the real connection, because the `ip`
column is `varbinary(16)` with conversion in both directions and a mocked finder cannot tell you
that round trip is wrong.

## Two conventions that are easy to leave stale

**`Listener::adminApiRedaction()` declares `geoblockLicenseKey` and `geoblockAccountId` as this
add-on's secrets, and they are the two halves of one credential.** An account id cannot
authenticate on its own, which is the argument for leaving it out; the rule is to declare the login
beside the password, because the pair is what a holder needs and only one half is hard to guess.
Until an add-on declares, the Admin API withholds every text setting it has as a precaution — which
here hid the country lists and the database path while protecting the key only because its name
reads like a credential. Add or rename an option and the declaration goes stale silently;
`tests/Unit/SecretsDeclarationTest.php` is what catches that. `xenforo-addon-secrets` has the
procedure. It is **not** a dependency on the Admin API: an event no installed add-on defines is
never fired.

**Every `\XF::logError()` and `logException()` begins with `Geoblock: `**, so a row is attributable
without reading its trace. The commands get theirs from `RendersReport::errorLogPrefix()`, abstract
so a command that forgot it does not load; everywhere else it is written inline and
`tests/Unit/ErrorLogPrefixTest.php` scans the source for a call that lacks it.

## Versioning

`addon.json` carries `version_id` and `version_string`, and they must be bumped together. The
encoding is documented beside `XF::$versionId` in `src/XF.php` — `abbccde`, where `d` is the
stability (alpha 1, beta 3, RC 5, stable 7, PL 9) and `e` is the level *within* that stability.
So `1060070` / `"1.6.0"` is stable level 0, and `1060111` / `"1.6.1a1"` is alpha 1 of the next
patch.

**Open the development cycle before the work, not at release time.** A tree still carrying the last
released version names its build zip over that release: the builder derives the filename from
`version_string` alone and renames over the destination with no prompt and no backup. From a
released `1.6.0` the cycle opens at the smallest bump, and the moves from there are:

    open the cycle 1060111 / "1.6.1a1"
    next alpha     1060112 / "1.6.1a2"
    raise to minor 1070011 / "1.7.0a1"
    release it     1060170 / "1.6.1"   or   1070070 / "1.7.0"

**Take the smallest bump even when the work looks bigger.** Raising later is free; lowering is not
available at all, because `AddOn::canUpgrade()` requires the json `version_id` to be strictly
greater than the installed one, and `AddOnController::actionUpgrade()` offers users no override.
The last four cycles are the worked example, in both directions: each opened at the next patch
alpha, each was raised to a minor once its scope was clear, and none could then be released as
that patch — once the tree carried `1050011`, the patch release `1040170` was below it and the ACP
would have refused it. That is the asymmetry rather than a mistake: the raise cost nothing and the
reverse is simply unavailable.

Nothing enforces the id/string pairing: `version_id` drives upgrade ordering and `version_string`
only shows in the ACP and names the zip, so a mismatch survives unnoticed. `1030110` paired with
`"1.3.1a1"` is the easy slip — that id is alpha level **0**, because `e` is the level within the
stability, not a spare digit. If a bump is ever refused the number is wrong rather than the check;
`--force` only skips the downgrade guard and is not the answer.

**Keep spaces out of `version_string`.** `AddOn::prepareVersionForFilename()` strips
`[^a-z0-9-_. ]` but *keeps* spaces, so the XF-conventional `"1.0.0 Beta 2"` produces
`Hampel-Geoblock-1.0.0 Beta 2.zip` — this add-on shipped three of those in 2019. It is legal and
it breaks anything that splits a listing on whitespace. Use `1.3.0b1` or `1.3.0-beta1`. Note also
that `sort -V` places a suffixed version *after* the version it suffixes, the reverse of the order
they were built, so `tail -1` on a sorted release listing is only right when the newest release
carries no suffix.

**`addon.json` has no trailing newline, and that is the format** — no Hampel add-on's does. Do not
add one: `json_hash` comes from `hashTextFile`, which strips `\r` but not `\n`, so a hand-added
newline leaves the hash stale and the ACP reports the add-on as modified until
`xf-addon:sync-json` runs.

## Legacy identity

`addon.json` declares `"legacy_addon_id": "GeoIP"` — this add-on upgrades in place from the XF 1.5
"GeoIP" add-on. `Setup.php` therefore carries two historical table renames
(`xf_ip_geo` → `xf_geoip_cache` → `xf_geoblock_cache`); do not collapse or renumber those steps.
`checkRequirements()` fails the install if `vendor/` is absent, since `composer_autoload` points at
it and a missing autoloader would fatal the forum.
