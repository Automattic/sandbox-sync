<?php
/**
 * Sandbox Sync test runner (no dependencies): php tests/run-tests.php
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/test-auth.php';
require __DIR__ . '/test-client.php';
require __DIR__ . '/test-search-replace.php';
require __DIR__ . '/test-tar.php';
require __DIR__ . '/test-env.php';
require __DIR__ . '/test-error-info.php';
require __DIR__ . '/test-start-confirmation.php';
require __DIR__ . '/test-source-state.php';
require __DIR__ . '/test-uploads-state.php';
require __DIR__ . '/test-files.php';
require __DIR__ . '/test-kept-entries.php';
require __DIR__ . '/test-reset-layout.php';
require __DIR__ . '/test-rollback-repeat.php';
require __DIR__ . '/test-db-codec.php';
require __DIR__ . '/test-db-shell.php';
require __DIR__ . '/test-plan.php';
require __DIR__ . '/test-job.php';
require __DIR__ . '/test-swap-recovery.php';
require __DIR__ . '/test-connections.php';
require __DIR__ . '/test-safety.php';
require __DIR__ . '/test-table-delta.php';
require __DIR__ . '/test-plugin-compare.php';
require __DIR__ . '/test-disk-space.php';
require __DIR__ . '/test-remembered-options.php';

ss_test_summary();
