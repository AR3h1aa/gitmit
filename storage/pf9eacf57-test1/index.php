<?php
/**
 * index.php - project list / launcher.
 */
require_once __DIR__ . '/inc/functions.php';

$projects = db()->query(
    'SELECT p.*,
            (SELECT COUNT(*) FROM files f WHERE f.project_id = p.id) AS file_count,
            (SELECT MAX(created_at) FROM activities a WHERE a.project_id = p.id) AS last_activity
     FROM projects p
     ORDER BY p.updated_at DESC'
)->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="aurora"></div>
<div class="app">

    <header class="topbar glass">
        <div class="brand">
            <div class="logo">◆</div>
            <div>
                <h1><?= e(APP_NAME) ?></h1>
                <p class="muted">Drop files in · review the diff · deploy to your document root</p>
            </div>
        </div>
        <button class="btn primary" id="newProjectBtn">+ New Project</button>
    </header>

    <main class="content">
        <section class="glass panel">
            <div class="panel-head">
                <h2>Your projects</h2>
                <span class="muted small"><?= count($projects) ?> total · shared by link, no login</span>
            </div>

            <?php if (!$projects): ?>
                <div class="empty">
                    <h3>No projects yet</h3>
                    <p class="muted">Create a project, then drag &amp; drop your codebase into it.
                       After a quick diff confirmation, it deploys to your document root.</p>
                </div>
            <?php else: ?>
                <div class="grid" id="projectGrid">
                    <?php foreach ($projects as $p): ?>
                        <a class="card glass" href="project.php?p=<?= e($p['uuid']) ?>">
                            <div class="card-top">
                                <h3><?= e($p['name']) ?></h3>
                                <?php if ((int)$p['file_count'] > 0): ?>
                                    <span class="badge ok"><?= (int)$p['file_count'] ?> files</span>
                                <?php else: ?>
                                    <span class="badge warn">empty</span>
                                <?php endif; ?>
                            </div>
                            <p class="muted small"><?= e($p['description'] ?: 'No description') ?></p>
                            <div class="card-foot">
                                <span class="muted small"><?= $p['last_activity'] ? time_ago($p['last_activity']) : 'never' ?></span>
                                <span class="muted small">→ <?= e($p['deploy_folder']) ?></span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>

<!-- New project modal: only name + description -->
<div class="modal-backdrop" id="newProjectModal">
    <div class="modal glass">
        <h2>Create a new project</h2>
        <p class="muted small">Just a name and a description. You'll drag your files in next.
            A unique shareable link is generated automatically — no account needed.</p>
        <form id="newProjectForm" class="stack">
            <label>Name
                <input type="text" name="name" required placeholder="My Website">
            </label>
            <label>Description <span class="muted">(optional)</span>
                <textarea name="description" rows="2" placeholder="What is this project for?"></textarea>
            </label>
            <div class="actions">
                <button type="button" class="btn ghost" data-close="newProjectModal">Cancel</button>
                <button type="submit" class="btn primary">Create project</button>
            </div>
        </form>
    </div>
</div>

<script src="assets/app.js"></script>
</body>
</html>
