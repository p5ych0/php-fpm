# Done criteria

No linter/unit test suite. A Dockerfile/entrypoint change is done only after:
1. `docker build --pull` succeeds (watch PECL/imagick compile steps — unpinned, most likely to break on base bumps).
2. `php -m` shows every ext from the Dockerfile enable list, no startup warnings on stderr; compare against previous release tag's `php -m`. Also diff `phpversion()` per PECL ext vs previous release — flag any major bump.
3. Functional smoke with the FULL ini set loaded (ext interactions matter: `php -n` hides them). Must include imagick PDF read (needs ghostscript), `examples/test_image_formats.php`, and `examples/test_swoole_concurrency.php` with a PostgreSQL reachable via `TEST_PG_DSN`/`TEST_PG_USER`/`TEST_PG_PASS` (no SKIP lines: coroutine pdo_pgsql, Swoole\Thread, task workers, parallel+coroutine regression).
4. `examples/*.php`: compare against the previous release tag, not against "all pass". Known pre-existing script failures: test_extensions (`psr` ext not installed), test_swoole (`Barrier::wait()` missing arg).
5. Laravel stack per `test-plan.md`: octane serves `/`, `/tasks-test` (Octane::concurrently on task workers), `/thread-test` (Swoole\Thread in a worker), `/redis-ping`, `/health` (all checks ok/skipped); queue job processed; reverb handshake 101 (or 400 with placeholder creds); files in `laravel-app/storage` owned by host uid.
6. Only then push (see `mem:release`).

Why pin checks exist: `mem:tech_stack` "Pins and why".
