<?php
/**
 * project.php - the single-project dashboard.
 *
 * Loads project by ?p=<uuid>, renders the dark glassy UI shell.  The dropzone
 * is the central element: drop files/folders, review the diff in a modal,
 * confirm -> files are saved into the app's project storage and deployed.
 */
require_once __DIR__ . '/inc/functions.php';

$uuid = (string)($_GET['p'] ?? '');
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
    http_response_code(404);
    echo 'Project not found.';
    exit;
}
$project = project_by_uuid($uuid);
if (!$project) {
    http_response_code(404);
    echo 'Project not found.';
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($project['name']) ?> · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="aurora"></div>
<div class="app">

    <header class="topbar glass">
        <div class="brand">
            <a href="index.php" class="logo" title="Back">◆</a>
            <div>
                <h1><?= e($project['name']) ?></h1>
                <p class="muted small"><?= e($project['description'] ?: 'No description') ?></p>
            </div>
        </div>
        <div class="topbar-actions">
            <div class="share" title="Anyone with this link has full access">
                <input readonly id="shareLink"
                       value="<?= e(CFG_BASE_URL . '/project.php?p=' . $project['uuid']) ?>">
                <button class="btn ghost sm" id="copyLinkBtn">Copy</button>
            </div>
        </div>
    </header>

    <div data-project="<?= e($project['uuid']) ?>" id="projectRoot">

        <!-- Status strip -->
        <section class="statrow">
            <div class="glass stat">
                <span class="stat-num" id="statFiles">0</span>
                <span class="stat-lbl">files</span>
            </div>
            <div class="glass stat">
                <span class="stat-num" id="statPending">0</span>
                <span class="stat-lbl">pending</span>
            </div>
            <div class="glass stat">
                <span class="stat-num" id="statVersions">0</span>
                <span class="stat-lbl">versions</span>
            </div>
            <div class="glass stat stat-wide">
                <span class="stat-num small-num" id="statDeploy" title="<?= e($project['deploy_folder']) ?>"><?= e($project['deploy_folder']) ?></span>
                <span class="stat-lbl">deploy target</span>
            </div>
        </section>

        <main class="dashboard">

            <!-- LEFT: dropzone + actions -->
            <section class="col-left">

                <!-- Central drop zone -->
                <div class="glass panel dropzone-panel">
                    <div class="panel-head">
                        <h2>Drop files to update the project</h2>
                        <label class="btn sm upload-btn">
                            ⤴ Choose files
                            <input type="file" id="uploadInput" multiple hidden>
                        </label>
                    </div>
                    <div class="dropzone big" id="dropzone">
                        <div class="dz-inner">
                            <div class="dz-icon">⤓</div>
                            <p><strong>Drag &amp; drop files or folders here</strong></p>
                            <p class="muted small">Your code is compared against the current project state.
                               You'll review what's added, changed or deleted before anything is saved.</p>
                        </div>
                    </div>
                    <div class="dropzone-hint muted small" id="dropHint">
                        Tip: dropping a whole folder again is how deletions inside it are detected.
                    </div>
                </div>

                <div class="glass panel">
                    <div class="panel-head">
                        <h2>Actions</h2>
                    </div>
                    <div class="action-grid">
                        <button class="btn primary" id="deployBtn">⚡ Re-deploy now</button>
                        <button class="btn ghost" id="downloadProject">⤓ ZIP project</button>
                        <button class="btn ghost" id="downloadDeploy">⤓ ZIP deployed</button>
                    </div>
                </div>

                <div class="glass panel">
                    <div class="panel-head">
                        <h2>Deploy preview</h2>
                        <span class="muted small" id="previewSummary">loading…</span>
                    </div>
                    <ul class="changelist" id="previewList">
                        <li class="muted">Loading…</li>
                    </ul>
                </div>
            </section>

            <!-- RIGHT: tabs -->
            <section class="col-right">
                <div class="glass panel tabs-panel">
                    <div class="tabs">
                        <button class="tab active" data-tab="files">Files</button>
                        <button class="tab" data-tab="versions">Versions</button>
                        <button class="tab" data-tab="activity">Activity</button>
                        <button class="tab" data-tab="settings">Settings</button>
                    </div>

                    <!-- Files tab -->
                    <div class="tab-pane active" data-pane="files">
                        <div class="files-toolbar">
                            <input type="text" id="fileSearch" placeholder="Filter files…" class="grow">
                            <button class="btn sm" id="newFileBtn">+ File</button>
                        </div>
                        <ul class="filetree" id="fileTree">
                            <li class="muted">Loading…</li>
                        </ul>
                    </div>

                    <!-- Versions tab -->
                    <div class="tab-pane" data-pane="versions">
                        <p class="muted small">A backup snapshot is taken automatically before every deploy and rollback.</p>
                        <ul class="versionlist" id="versionList"><li class="muted">Loading…</li></ul>
                    </div>

                    <!-- Activity tab -->
                    <div class="tab-pane" data-pane="activity">
                        <ul class="timeline" id="activityList"><li class="muted">Loading…</li></ul>
                    </div>

                    <!-- Settings tab -->
                    <div class="tab-pane" data-pane="settings">
                        <div class="stack">
                            <label>Project name
                                <input type="text" id="setName" value="<?= e($project['name']) ?>">
                            </label>
                            <label>Description
                                <textarea id="setDesc" rows="3"><?= e($project['description'] ?? '') ?></textarea>
                            </label>
                            <label>Deploy folder <span class="muted">(target document root)</span>
                                <input type="text" id="setDeploy" value="<?= e($project['deploy_folder']) ?>">
                            </label>
                            <label>Deploy-ignore patterns <span class="muted">(one per line, * and ** globs)</span>
                                <textarea id="setIgnore" rows="4" placeholder="&#10;*.log&#10;tmp/**&#10;.env"><?= e($project['deploy_ignore'] ?? '') ?></textarea>
                            </label>
                            <div class="actions">
                                <button class="btn primary sm" id="saveSettingsBtn">Save</button>
                                <button class="btn danger sm" id="deleteProjectBtn">Delete project</button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </main>
    </div>
</div>

<!-- Diff confirmation modal -->
<div class="modal-backdrop" id="diffModal">
    <div class="modal glass wide">
        <div class="modal-head">
            <h2>Review changes</h2>
            <button class="btn ghost sm" data-close="diffModal">✕</button>
        </div>
        <p class="muted small" id="diffSummary">Comparing dropped files against the current project…</p>
        <ul class="changelist tall" id="diffList"><li class="muted">Working…</li></ul>
        <div class="actions">
            <button class="btn ghost" id="diffDiscard">Discard</button>
            <button class="btn primary" id="diffApply">Confirm &amp; deploy</button>
        </div>
    </div>
</div>

<!-- Editor modal -->
<div class="modal-backdrop" id="editorModal">
    <div class="modal glass wide">
        <div class="modal-head">
            <h2 id="editorTitle">Edit file</h2>
            <button class="btn ghost sm" data-close="editorModal">✕</button>
        </div>
        <div class="editor-wrap">
            <textarea id="editorBody" spellcheck="false"></textarea>
        </div>
        <div class="actions">
            <button class="btn ghost" data-close="editorModal">Cancel</button>
            <button class="btn primary" id="editorSave">Save &amp; deploy</button>
        </div>
    </div>
</div>

<!-- Generic prompt modal -->
<div class="modal-backdrop" id="promptModal">
    <div class="modal glass">
        <h2 id="promptTitle">Input</h2>
        <input type="text" id="promptInput">
        <div class="actions">
            <button class="btn ghost" data-close="promptModal">Cancel</button>
            <button class="btn primary" id="promptOk">OK</button>
        </div>
    </div>
</div>

<script>window.PROJECT = <?= json_encode(['uuid' => $project['uuid']]) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>
