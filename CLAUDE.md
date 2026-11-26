# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Scope

This is one XenForo add-on — `Hampel/Geoblock`, "Geoblock Registrations". It sits at
`src/addons/Hampel/Geoblock/` inside a XenForo install and is its own git repository; the
install around it is not.

Where the install has an `AGENTS.md` at its root, read it first — it carries the XF conventions,
the `_output`/`_data` boundary, the `cmd.php` command signatures and the per-add-on git layout.
This file covers only what is specific to Geoblock. `TESTING.md` holds the checks and what is not
yet covered.

## Commands

Run from this directory — it is the git repo. `cmd.php` resolves the install from its own location,
so the relative path works unchanged.

```bash
composer install                                  # first time; vendor/ is gitignored
vendor/bin/phpunit                                # whole suite
vendor/bin/phpunit --filter SubcontainerTest      # one test class
vendor/bin/phpstan analyse                        # static analysis; level in phpstan.neon
vendor/bin/xenforo-phpstan generate --check       # is the forum's shared stub set current?

php ../../../../cmd.php xf-dev:import --addon=Hampel/Geoblock
php ../../../../cmd.php xf-addon:export Hampel/Geoblock
php ../../../../cmd.php xf-addon:build-release Hampel/Geoblock

php ../../../../cmd.php geoblock:config             # settings, and never a credential
php ../../../../cmd.php geoblock:validate           # whether a lookup and a decision would work
php ../../../../cmd.php geoblock:update-database    # download the database now
```

`validate` exits 1 for a failure and 0 for a warning, with `--strict` turning a warning into 2 —
the shared contract, **not** the monitoring-plugin numbering. `xenforo-addon-validate` is the
authority. `Cli/RendersReport.php` is `Hampel/Monolog`'s with the namespace changed, so **fix that
add-on's and take it again rather than improving this copy**.

**`validate --unattended` is accepted and does nothing**, and must not change a row: the proof
lookup goes to the reader directly rather than through `getIpGeo()`, so nothing is written or sent.
It exists because `validate --strict --unattended` is one command line a monitor runs against every
add-on, and an unknown option fails that line. Two tests pin it; do not remove it as unused.

`build.json` runs `composer install --no-dev` into the build, removes `phpunit.xml`,
`phpstan.neon`, `tests/`, `TESTING.md` and both Claude files, then moves the remaining root `*.md`
to the zip root. **The `rm` line has to stay before the `mv`**, or it silently matches nothing.

## The PHP floor is 7.4, set by our own syntax

**Declared in three places that must agree** — `addon.json` `require.php`, `composer.json`
`require.php`, and the README — and set by `Cli/RendersReport.php`'s typed properties, not by the
dependencies, which only want 7.2. The XF floor implies nothing about it: XenForo 2.3.12 itself
runs on 7.2.

**That the three agree proves nothing**; they agreed at 7.2 while the code needed 7.4, and 1.5.0
shipped that way. The real check is `php -l` over the shipped tree at the floor, in `TESTING.md`.

**Below the floor the whole forum's `cmd.php` dies, not just this add-on.**
`Runner::registerCommands()` calls `class_exists()` on every add-on's `Cli/Command` classes before
any try/catch and before the app exists, so a ParseError in the trait takes out every command with
no error-log row. So raising the floor is the fix — never de-type the copy.

**`config.platform.php` is 8.3 and is deliberately not the floor**: Composer applies the pin to dev
dependencies too, and the test toolchain needs 8.3. The cost is that runtime packages can resolve
above the floor and ship, so `maxmind/web-service-common` is pinned `^0.9.0` (0.11 needs 8.1). After
any `composer update`, check the lock's `packages` array, not `packages-dev`; the command is in
`TESTING.md`.

**`league/flysystem-memory` stays `^1.0` because of XenForo.** Core ships `league/flysystem` 1.0.70
and its autoloader wins every `League\Flysystem\*` class; only `MemoryAdapter`, which core lacks,
comes from our tree. A 3.x adapter would pair with a flysystem it never gets.

**So `composer.json` ignores two flysystem advisories by id.** Since Composer 2.11 an advisory
blocks resolution, every flysystem 1.x is affected and none will be patched, so without the
ignore `composer update` refuses outright. It is dev-only — `composer audit --no-dev` is clean —
and comes off with the `^1.0` above, once core moves off flysystem 1.x.

## Two unrelated things called "test"

- **`Test/`** (`Hampel\Geoblock\Test\*`) — **not** PHPUnit. The interactive diagnostics on the ACP
  *Checks and Tests* page. `AbstractTest` subclasses implement `run()` and accumulate `$messages`,
  built through the `geoblock.test` factory registered in `Listener::appAdminSetup()`.
- **`tests/`** — the PHPUnit suite, on `hampel/xenforo-test-framework`.

**`Test/IsoDeciderTest::decider()` is a second copy of the block/moderate policy**, which really
lives in `Spam\Checker\Geoblock::check()` and `XF\Service\User\Registration::geoblockCheckEu()`.
Change one and update all three.

## Lookup pipeline

Everything funnels through `SubContainer\Maxmind::getIpGeo($ip, $bypassCache = false)`, the
`geoblock` sub-container registered in `Listener::appSetup()`. Order matters:

1. **Test mode** (`Option\TestMode`) returns a canned `IpGeo('10.0.0.1', 'XX', 'Test Mode')`.
2. `Repository\GeoIp::checkPrivateOrReserved()` — invalid IPs get iso `??` with
   `geoblock_invalid_address`, private/reserved get `??` with `geoblock_private_or_reserved`. A
   routable IP returns `null`: keep going.
3. Request-scoped cache (`$lookupCache` on the repository).
4. DB cache — `xf_geoblock_cache`, via `Finder\GeoIp::getGeoIp()`.
5. The `.mmdb` reader, only `if ($this->isConfigured())`. A hit writes back to both caches.

Returning `null` means "could not decide", and every caller treats that as **allow**.

**`isConfigured()` asks whether there is a database, not whether there is a licence key.** It gates
the spam provider, step 5 and the ACP diagnostics; the key only *downloads* the database. Requiring
it made the add-on inert on a forum supplying its own database. `SubcontainerTest` pins both ways.

**`getIpGeo()` takes a dotted-quad string, never packed binary.** Conversion for the
`varbinary(16)` column happens at the database boundary, in `Finder\GeoIp::getGeoIp()` and
`Entity\GeoIp::verifyIp()`. A caller that converts first gets iso `??` at step 2 with no error —
which is how `geoblockCheckEu()` made EU blocking a no-op in every release until 1.4.0.
`tests/Unit/RegistrationEuTest.php` pins the contract.

`IpGeo` is an immutable value object and the only currency between layers. `newFromModel()`
degrades `country` → `registeredCountry` → continent-only (`01`, "Anonymous Proxy") → `00` "Other
Country", so a thin record never throws. `Entity\GeoIp::ip` converts via `XF\Util\Ip` in both
directions — never assign a dotted-quad expecting it to round-trip outside the entity.

## Two block paths, and why

- **Denied / approved country lists** run as a XenForo spam provider (`Spam\Checker\Geoblock`),
  registered from `Listener::spamUserProviders()` only when `isConfigured()` is true.
- **EU blocking** must reject outright, which a provider cannot do, so it lives in the
  `XF\Service\User\Registration` extension: `geoblockCheckEu()` after `parent::checkForSpam()`,
  bailing if already `rejected`, then `$user->rejectUser()` with decision type `Geoblock-EU`.

The approved list wins over everything, including EU.

## Options are wrapped, always

Every option has a class in `Option/` and business logic reads it there — `Denied::inList($iso)`,
`RejectEu::isEnabled()`, `AccountId::get()` — never `\XF::options()->geoblockX` inline.
`Option\Helper` normalises the country-code lists on save and splits them on read.
`DatabasePath` yields both a canonical path (for `GeoIp2\Database\Reader`) and an
`internal-data://` path (for `$app->fs()`); the tests swap both. `AccountId::get()` trims, because
it is pasted from another website.

## MaxMind database updates

`Maxmind\DatabaseExtractor` downloads `GeoLite2-Country.tar.gz`, extracts it with `PharData` and
moves the `.mmdb` into `internal_data/` through the abstracted filesystem. It calls
`stream_wrapper_restore('phar')` first, because XenForo unregisters the wrapper (hence `phar` in
`addon.json`), and `recurseArchive()` descends one level into MaxMind's dated folder.

Triggered weekly by `Cron\UpdateDatabase` and from ACP *Tools → Update MaxMind Database*
(`XF\Admin\Controller\Tools::actionHampelGeoblockUpdateMaxmind`). `Cron\CleanUp` prunes cache rows
older than `Option\CacheExpiry` days — named "daily", but its cron entry runs it monthly.

### The account ID chooses between two download endpoints

**Set, the download goes to the current endpoint with HTTP Basic auth; empty, the legacy URL with
the licence key in the query string, which MaxMind still serves** (401 *Invalid license key*
unauthenticated, measured 2026-10-20). So nothing has to be configured on upgrade day.
`SubContainer\Maxmind::usesAuthenticatedDownload()` is the single place that decides, and
`geoblock:validate` warns while a forum is on the legacy path. Both need the licence key.

**The authenticated path uses the TRUSTED reader, which is the opposite of what it looks like.**
MaxMind answers with a 302 to presigned storage on another host, and `Authorization` must not
follow it:

- `clientUntrusted` has `allow_redirects => false` (`SubContainer/Http.php:21`, forced again at
  `Reader.php:100`), so XenForo follows redirects itself with `$options` unchanged
  (`Reader.php:200-206`) — credentials included.
- `client` keeps Guzzle's `RedirectMiddleware`, which drops `Authorization` and `Cookie` on a
  cross-origin hop, scheme changes included (`RedirectMiddleware.php:219-223`).

The protection is Guzzle's, so `test_credentials_do_not_follow_the_redirect_to_another_host` pins
it. The cost is `getUntrusted()`'s SSRF protection, acceptable only because the host is a constant.
**Do not move the authenticated download back to `getUntrusted()`.**

**An HTTP error status is a failure, since 1.7.0.** The reader reports only transport failures
through `$error`, so a 401 used to surface as *Could not read PharData*. `checkResponse()` quotes
MaxMind's own reason, which is what says which credential is wrong; `redactLicenseKey()` keeps the
legacy URL's key out of the log.

### Turning automatic updates off has to stay silent

With `Option\AutoUpdate` off there is no key to find, so `Cron\UpdateDatabase` returns before
`updateDatabase()` rather than logging a missing key weekly. What replaces that alarm is
`geoblock:validate`'s age check — without it a stale database answers confidently and nobody hears.

## Tests

`tests/TestCase.php` sets `$addonsToLoad = ['Hampel/Geoblock']`, so the suite boots a real XF app
with only this add-on active.

**`hampel/xenforo-test-framework` is `^5.0` for a reason — do not relax it.** Before 4.3.2 the
isolated extension map used the raw `from_class` spelling while XF 2.3 keys on
`XF::getClassForAlias()`, and both our extensions use pre-2.3 names (the `2020070` floor requires
them), so **neither was applied inside the suite**, silently. Any test of an extension should start:

```php
$this->assertInstanceOf(
    \Hampel\Geoblock\XF\Service\User\Registration::class,
    $this->app->service(\XF\Service\User\Registration::class)
);
```

The framework's helpers do the heavy lifting: `mockRepository()`, `swap()` (for
`database.canonical`/`database.abstracted`), `setOption()`, `fakesErrors()` +
`assertExceptionLogged()`, `expectPhrase()`.

- `tests/mock/country.mmdb` is a real cut-down MaxMind database; `mockMmdb()` points the reader at
  it, so `8.8.8.8` exercises the genuine reader with no network. `*-country.json` feed
  `IpGeo::newFromModel()` directly.
- `tests/mock/*.tar.gz` are pre-built, because building them at run time needs the phar wrapper
  restored twice in one process, which emits a notice.
- **`DatabaseExtractorTest` fakes two clients**: `fakesHttp($r, true)` for the legacy path through
  `getUntrusted()`, `fakesHttp($r)` for the authenticated path — fake the wrong one and a real
  request goes out. `setLegacyPrefix()` must name a host `getUntrusted()` accepts, both paths save
  through Guzzle's `sink` (which `fakesHttpByUrl()` ignores), and it uses the real filesystem under
  a namespaced directory, so `swapFs('internal-data')` breaks it. A followed redirect records as a
  second request.
- `GeoIpCacheTest` uses `UsesDatabaseTransactions` against the real connection, because only that
  catches a wrong `varbinary(16)` round trip.

## PHPStan is at max

**`phpstan.neon` is at level `max` with no baseline**, through `hampel/xenforo-phpstan`, reached
2026-11-27. Run `vendor/bin/phpstan analyse` with the suite. Check the forum's shared stub set
with `generate --check`; never run `generate`, which rewrites the set every add-on on the forum
reads.

- **Type the add-on's source with docblocks, not native types.** They cost nothing on the 7.4
  floor, and a native return type on a method overriding core is a fatal in an XFCP chain that
  PHPStan, reading the add-on alone, cannot see. The tests run only on the toolchain's PHP and
  take native types.
- **Mock with the string form, `$mock->expects('method')->with(...)`.** It is typed whatever the
  mock is declared as. The higher-order `expects()->method(...)` is typed only on a mock declared
  `Thing&MockInterface`; on a bare `MockInterface`, which is what the framework's `mockRepository()`
  and `mockFinder()` closures receive, it is `method.notFound` and everything chained after it is
  `mixed`. The two are the same expectation to Mockery.
- **Where core returns `mixed` and the value is always one type** — `getIp()`, `config()`,
  `getValue()` on a binary column — an inline `@var` says so with the reason. Where it can
  genuinely be something else, check it.

## Three conventions that are easy to leave stale

**`Listener::adminApiRedaction()` declares `geoblockLicenseKey` and `geoblockAccountId`**, the two
halves of one credential — declare the login beside the password. Undeclared, the Admin API
withholds every text setting. Add or rename an option and the declaration goes stale silently;
`tests/Unit/SecretsDeclarationTest.php` catches it, and `xenforo-addon-secrets` has the procedure.
It is not a dependency on the Admin API.

**`geoblock:validate`'s checks live in `Check\HealthCheck`, and the command only renders them.**
`Listener::adminApiValidate()` declares every public method to the Admin API, which runs them over
HTTP and returns outcomes only, so its labels are the only text a reader sees. A check added to the
class is rendered by the command and declared in the same commit, and marked `'api' => true` only
while it writes, sends and fetches nothing; `tests/Unit/ValidateDeclarationTest.php` catches either
half missing. A check with nothing to say returns no rows, which the API reports as skipped.

**Every `\XF::logError()` and `logException()` begins with `Geoblock: `.** The commands get it from
`RendersReport::errorLogPrefix()`; elsewhere it is inline, and `tests/Unit/ErrorLogPrefixTest.php`
scans the source for a call without it.

## Versioning

`addon.json` `version_id` and `version_string` are bumped together, encoded `abbccde` per
`XF::$versionId` in `src/XF.php`: `d` is stability (alpha 1, beta 3, RC 5, stable 7, PL 9) and `e`
the level within it. `1060070` is `1.6.0`; `1060111` is `1.6.1a1` (not `1060110`, which is level 0).

**Open the cycle before the work, at the smallest bump.** The builder names the zip from
`version_string` alone and renames over an existing one with no prompt, so a tree still carrying a
released version overwrites that release's zip. From a released `1.6.0`:

```text
open the cycle 1060111 / "1.6.1a1"
next alpha     1060112 / "1.6.1a2"
raise to minor 1070011 / "1.7.0a1"
release it     1060170 / "1.6.1"   or   1070070 / "1.7.0"
```

**Raising later is free; lowering is impossible**, because `AddOn::canUpgrade()` requires a strictly
greater id and the ACP offers no override — once the tree carries `1070011`, `1.6.1` is gone. The
last four cycles all opened at a patch and were raised. If a bump is refused, the number is wrong;
`--force` is not the answer.

- **No spaces in `version_string`** — the filename keeps them (`1.0.0 Beta 2.zip`, three shipped in
  2019). Use `1.3.0b1`. And `sort -V` places a suffixed version after its release.
- **`addon.json` has no trailing newline, and that is the format.** A hand-added one leaves
  `json_hash` stale until `xf-addon:sync-json` runs.

## Legacy identity

`addon.json` declares `"legacy_addon_id": "GeoIP"` — this upgrades in place from the XF 1.5 "GeoIP"
add-on, so `Setup.php` carries two historical renames (`xf_ip_geo` → `xf_geoip_cache` →
`xf_geoblock_cache`). Do not collapse or renumber those steps. `checkRequirements()` fails the
install if `vendor/` is absent, since a missing autoloader would fatal the forum.
