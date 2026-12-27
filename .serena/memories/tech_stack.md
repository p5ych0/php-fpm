# Tech stack (v8.5-zts-alpine)

- Base: official `php:8.5-zts-alpine` (ZTS required by `parallel` and `Swoole\Thread`). Tag floats: patch version AND default Alpine release change. Check both when rebuilding.
- Core exts via `docker-php-ext-install`: bcmath calendar intl exif gmp gettext mbstring pcntl pgsql pdo_pgsql pdo_mysql zip gd(freetype+jpeg) soap sockets. OPcache is compiled into PHP >= 8.5 — do NOT list it in ext-install (`make install-modules` fails: no modules/*).
- PHP 8.5 adds built-in `uri` and `lexbor` exts (65 modules vs 63 on 8.4). Removed `ext/standard/php_smart_string.h` (why imagick `develop` breaks).
- PECL: all unpinned (latest at build time). swoole is built manually from `pecl download` (not `pecl install`), because `patches/swoole-putenv.patch` is applied first; flags `--enable-swoole-thread --enable-swoole-pgsql --enable-brotli` (brotli is the pecl default): `Swoole\Thread` + coroutine hook for pdo_pgsql (`SWOOLE_HOOK_PDO_PGSQL`, only defined with that flag).
- ds is 2.x (Seq/Map/Set/Heap/Pair + Key interface; Vector/Deque/Stack/Queue/PriorityQueue/Hashable removed). Downstream apps don't use Ds directly; symfony/uid auto-switches to `Ds\Key`. Changelog: https://github.com/php-ds/ext-ds/blob/master/CHANGELOG.md
- redis: built manually from `pecl download` with `--enable-redis-igbinary` (not `pecl install`).
- imagick: from PECL (3.8.1+; the GitHub `develop` branch is stale since 2025-03 and does not compile on PHP 8.5).
- `php.ini` sets `opcache.enable_cli=1`: Octane/Horizon/scheduler are CLI SAPI; without it OPcache and PHP_OPCACHE_PRELOAD are silently inactive in workers (was the case until 2026-09-28).
- Runtime-only apk deps in final stage: ghostscript (imagick PDF read), imagemagick, librdkafka, libuv, icu-libs, postgresql-libs, nodejs/npm (+ global chokidar-cli for `octane --watch`), supervisor, su-exec, shadow.
- Media formats: Alpine's imagemagick is built with heic/jxl/rsvg delegates but splits those coders into `imagemagick-heic|jxl|svg` subpackages; installing them in the final stage is enough (imagick loads coders at runtime, no recompile). libheif pulls libde265+dav1d decoders; `libheif-aom` adds AVIF encode. `libheif-x265` deliberately omitted: HEIC is read-only (upload input only). gd built `--with-webp --with-avif` (needs libwebp-dev/libavif-dev in builder, libwebp/libavif in final). `ffmpeg` (~94 MiB, Alpine GPL build) is for video uploads. `examples/test_image_formats.php` + `examples/fixtures/sample.heic` cover all of it.
- ICU data is English-only (Alpine `icu-data-en`): non-en locales in intl silently fall back to en. Pre-existing, not a regression.
- Tooling baked in: composer (latest installer), phpunit.phar (latest).
- Target app stack: Laravel 12 + Octane (Swoole) + Reverb + Redis queues.
- amd64 only builds so far.

## swoole + ext-parallel (history; why the thread build matters)
- Swoole apps (Octane) use Swoole's own concurrency: task workers (`Octane::concurrently`), `Swoole\Thread`, coroutines. ext-parallel stays installed for scripts without Swoole. Measured 2026-12-11 inside Octane, 5 I/O tasks of 60 ms: sequential 296 ms, ext-parallel 71, Octane::concurrently 61, coroutines 75 (only with `enable_coroutine`), Swoole\Thread 79, Laravel process driver 320.
- `Coroutine\run()` inside a default Octane request is fatal ("reactor wait failed, Resource busy"): Octane sets `enable_coroutine=false`.
- Old crash: without `--enable-swoole-thread`, `SW_THREAD_LOCAL` is empty, so `PHPCoroutine::options` etc. are process globals. A parallel thread's RSHUTDOWN (`PHPCoroutine::shutdown()`, swoole_coroutine.cc:496) frees the main thread's array from the wrong Zend heap -> `zend_mm_heap corrupted`. Hidden until 6.2.3 by the #6262 RINIT segfault + parallel 1.2.13's SIGSEGV bailout; exposed by the #6263 backport (`481546db3`, swoole 6.2.4+). swoole rejected the guard fix (#6265: "third-party threads unsupported").
- With `--enable-swoole-thread` that state is `thread_local`, and the crash is gone (swoole 6.3.1 + parallel 1.2.13/1.2.16). `examples/test_swoole_concurrency.php` check 6 guards this; it fails with exit 134 on a non-thread build.

## swoole putenv() patch
- The thread build of swoole replaces `putenv()` and (6.3.3) frees the old string of a variable while `environ` still points to it: segfault on the second `putenv()` of a variable, e.g. each application boot in a Laravel PHPUnit run. Repo issue #3, upstream https://github.com/swoole/swoole-src/issues/6616.
- `patches/swoole-putenv.patch` fixes it; `examples/test_swoole_putenv.php` guards it. If the build stops at `patch`, check if the new swoole release has the fix. If yes, remove the patch and keep the test.
