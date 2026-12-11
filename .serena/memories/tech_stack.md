# Tech stack (v8.5-zts-alpine)

- Base: official `php:8.5-zts-alpine` (ZTS required by `parallel`). Tag floats: patch version AND default Alpine release change. Check both when rebuilding.
- Core exts via `docker-php-ext-install`: bcmath calendar intl exif gmp gettext mbstring pcntl pgsql pdo_pgsql pdo_mysql zip gd(freetype+jpeg) soap sockets. OPcache is compiled into PHP >= 8.5 — do NOT list it in ext-install (`make install-modules` fails: no modules/*).
- PHP 8.5 adds built-in `uri` and `lexbor` exts (65 modules vs 63 on 8.4). Removed `ext/standard/php_smart_string.h` (why imagick `develop` breaks).
- PECL: igbinary ds raphf mongodb uv rdkafka unpinned (latest at build time); `parallel` and `swoole` PINNED — see below.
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

## Pins and why (do not unpin without re-testing)
- `swoole-6.2.3` (pinned 2026-12-11): PECL swoole 6.3.1 aborts with `zend_mm_heap corrupted` at shutdown when a `parallel\Runtime` and a swoole coroutine run in one process, in either order, with parallel 1.2.13 or 1.2.16. Each one alone works. Under investigation; unpin only after `examples/test_parallel_swoole.php` and both-order smoke pass.
- `parallel-1.2.13`: swoole's RINIT (`zm_activate_swoole` -> `swoole_set_task_tmpdir` -> `sw_tg_buffer()`) derefs a NULL thread-local buffer in any thread swoole didn't create, i.e. every `parallel\Runtime` thread. Upstream: https://github.com/swoole/swoole-src/issues/6262
  - parallel <=1.2.13 had a catch-all SIGSEGV handler that `zend_bailout()`ed past it; parallel >=1.2.14 (krakjoe/parallel#378) narrowed it, so `new Runtime()` kills the process.
  - The 1.2.13 recovery works ONLY if parallel loads before swoole. Holds today because `docker-php-ext-parallel.ini` sorts before `docker-php-ext-swoole.ini` in conf.d. Don't rename/reorder those ini files.
  - Side effect even when "working": RINIT of exts loaded after swoole (uv, zip, opcache) is skipped in parallel threads.
  - swoole/swoole-src#6263 (merged 2026-09-29 to master = 6.3.0RC1 line, NOT in any PECL release as of 2026-09-29; no 6.2.x backport branch exists) fixes only the tmpdir NULL deref. With it, `Coroutine\run()` in the main thread followed by `new Runtime()` still aborts with `zend_mm_heap corrupted`: `PHPCoroutine::options` etc. are `SW_THREAD_LOCAL`, which is empty without `--enable-swoole-thread`, so swoole RSHUTDOWN in the parallel thread frees the main thread's array (`swoole_coroutine.cc:474`). That order is exactly Octane (server running) -> request creates a Runtime. Follow-up posted on #6262.
  - Second fix: swoole/swoole-src#6265 (RINIT/RSHUTDOWN return early in non-main threads on ZTS builds without SW_THREAD). Verified 2026-09-29 on our full 8.5 image with swoole@85b7975 + parallel 1.2.15 unpinned: all crash patterns pass, Octane `/parallel-test` 20/20 inside Swoole workers, no regressions in what works inside parallel threads (swoole PHP library functions like `Coroutine\run()` are unavailable there, same as today).
  - Unpin criteria: a PECL swoole release containing BOTH #6263 and #6265 (will be the 6.3.0 line; master is 6.3.0RC1). Then drop `parallel-1.2.13` -> `parallel`, rebuild, and re-run smoke in both orders (runtime->coroutines, coroutines->runtime) plus the Laravel `/parallel-test` route. If swoole is also bumped to a new major/minor, re-run the pulse/strumok suites.
