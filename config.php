<?php
/**
 * config.php
 * ----------
 * Central configuration.  Every constant has a safe default so the app runs
 * out of the box; override any value via environment variables when deploying
 * under Laragon / Apache / nginx / PHP built-in server.
 *
 *   DB_HOST / DB_NAME / DB_USER / DB_PASS / DB_PORT  -> database connection
 *   APP_BASE_URL                                     -> public base URL (shared links)
 *   APP_DEPLOY_ROOT                                  -> default deploy root (per-project
 *                                                      sub-folder created underneath)
 */

// --- Database ---------------------------------------------------------------
const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_NAME = 'gitmit';
const DB_USER = 'root';
const DB_PASS = '';                       // Laragon default is empty

// --- App --------------------------------------------------------------------
const APP_NAME       = 'Local Git Hub';
const APP_BASE_URL   = 'http://localhost:8080';          // overridden by env if set
const APP_DATA_DIR   = __DIR__ . '/data';                // backups, archives, temp
const APP_STORAGE_DIR= __DIR__ . '/storage';             // per-project source of truth
const APP_DEPLOY_ROOT= 'C:\laragon\www\GitMit\documents';       // default deploy root

// allow env overrides without editing this file
(function () {
    if (getenv('DB_HOST'))  define('CFG_DB_HOST', getenv('DB_HOST'));   else define('CFG_DB_HOST', DB_HOST);
    if (getenv('DB_PORT'))  define('CFG_DB_PORT', (int)getenv('DB_PORT')); else define('CFG_DB_PORT', DB_PORT);
    if (getenv('DB_NAME'))  define('CFG_DB_NAME', getenv('DB_NAME'));   else define('CFG_DB_NAME', DB_NAME);
    if (getenv('DB_USER'))  define('CFG_DB_USER', getenv('DB_USER'));   else define('CFG_DB_USER', DB_USER);
    if (getenv('DB_PASS'))  define('CFG_DB_PASS', getenv('DB_PASS'));   else define('CFG_DB_PASS', DB_PASS);
    if (getenv('APP_BASE_URL'))  define('CFG_BASE_URL', getenv('APP_BASE_URL'));  else define('CFG_BASE_URL', APP_BASE_URL);
    if (getenv('APP_DEPLOY_ROOT'))define('CFG_DEPLOY_ROOT', getenv('APP_DEPLOY_ROOT')); else define('CFG_DEPLOY_ROOT', APP_DEPLOY_ROOT);
})();

// Make sure the runtime dirs exist.
foreach ([APP_DATA_DIR, APP_STORAGE_DIR] as $d) {
    if (!is_dir($d)) @mkdir($d, 0775, true);
}

// --- Files / security constraints ------------------------------------------
const MAX_EDIT_BYTES   = 2 * 1024 * 1024;     // 2 MiB max for the inline editor
const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;    // 64 MiB per single uploaded file
const MAX_DROP_TOTAL   = 256 * 1024 * 1024;   // 256 MiB total per drop

// Patterns ignored when DEPLOYING (matched against the relative file path,
// supporting * and ** globs).  Project-level deploy_ignore is appended to this
// list at deploy time.
const DEPLOY_IGNORE = [
    '.DS_Store',
    'Thumbs.db',
    '__MACOSX/**',
    '.git/**',
    '.gitignore',
    '.vscode/**',
    '.idea/**',
];

// Fragments whose path match is skipped entirely during indexing/staging.
const SCAN_IGNORE = [
    '.git', '.svn', '.hg', '.idea', '.vscode', 'node_modules',
    '__MACOSX', '.DS_Store', 'Thumbs.db',
];
