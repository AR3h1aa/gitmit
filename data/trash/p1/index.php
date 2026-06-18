<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laragon - Projects</title>

    <style>
        @import url('https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600&display=swap');

        :root {
            --bg: #0a0a12;
            --glass: rgba(20, 20, 35, 0.88);
            --accent: #00eaff;
            --text: #e0e0ff;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Vazirmatn', system-ui, sans-serif;
            background: linear-gradient(135deg, #0a0a12 0%, #1a1a2e 100%);
            color: var(--text);
            min-height: 100vh;
            padding: 40px 20px;
            line-height: 1.6;
        }

        .container {
            max-width: 920px;
            margin: 0 auto;
        }

        header {
            text-align: center;
            margin-bottom: 40px;
        }

        h1 {
            font-size: 2.9rem;
            background: linear-gradient(90deg, #00eaff, #9d7cff);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #a0a0cc;
            font-size: 1.1rem;
        }

        .glass {
            background: var(--glass);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.7);
        }

        .search-container {
            padding: 20px 24px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }

        .search {
            width: 100%;
            padding: 16px 20px;
            background: rgba(255,255,255,0.06);
            border: 1px solid rgba(255,255,255,0.1);
            border-radius: 9999px;
            color: white;
            font-size: 1.1rem;
            outline: none;
            transition: all 0.3s;
        }

        .search:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 4px rgba(0, 234, 255, 0.15);
        }

        .list {
            list-style: none;
            max-height: 75vh;
            overflow-y: auto;
        }

        .folder-item {
            display: flex;
            align-items: center;
            padding: 20px 28px;
            text-decoration: none;
            color: inherit;
            border-bottom: 1px solid rgba(255,255,255,0.08);
            transition: all 0.3s ease;
        }

        .folder-item:last-child {
            border-bottom: none;
        }

        .folder-item:hover {
            background: rgba(0, 234, 255, 0.12);
            transform: translateX(12px);
        }

        .icon {
            font-size: 2.4rem;
            margin-left: 18px;
            transition: transform 0.4s;
        }

        .folder-item:hover .icon {
            transform: scale(1.25) rotate(10deg);
        }

        .details {
            flex: 1;
        }

        .name {
            font-size: 1.2rem;
            font-weight: 500;
            margin-bottom: 4px;
        }

        .path {
            font-size: 0.9rem;
            color: #8888aa;
        }

        .arrow {
            font-size: 1.8rem;
            color: var(--accent);
            opacity: 0.7;
            transition: 0.3s;
        }

        .folder-item:hover .arrow {
            opacity: 1;
            transform: translateX(6px);
        }

        .empty {
            padding: 80px 20px;
            text-align: center;
            color: #777;
        }

        footer {
            text-align: center;
            margin-top: 35px;
            color: #555577;
            font-size: 0.95rem;
        }
    </style>
</head>
<body>
    <div class="container">
         <header>
            <h1>🌌 Laragon</h1>
            <p class="subtitle">انتخاب پروژه خود را انجام دهید</p>
            
            <div style="margin-top: 20px; text-align: center;">
                <a href="http://localhost/phpmyadmin/" target="_blank" 
                   style="display: inline-flex; align-items: center; gap: 10px; 
                          background: linear-gradient(90deg, #00eaff, #9d7cff);
                          color: white; padding: 14px 32px; border-radius: 9999px;
                          text-decoration: none; font-weight: 600; font-size: 1.1rem;
                          box-shadow: 0 10px 30px rgba(0, 234, 255, 0.3);
                          transition: all 0.3s ease;">
                    <span style="font-size: 1.4rem;">🗄️</span>
                    phpMyAdmin
                </a>
            </div>
        </header>

        <div class="glass">
            <div class="search-container">
                <input type="text" id="search" class="search" placeholder="جستجو در پروژه‌ها... (برای جستجو / را بزنید)" autofocus>
            </div>

            <ul class="list" id="folder-list">
                <?php
                $dir = __DIR__;
                $exclude = ['.', '..', 'index.php', 'index.html', 'favicon.ico'];
                $items = array_diff(scandir($dir), $exclude);

                $folders = [];
                foreach ($items as $item) {
                    if (is_dir($dir . DIRECTORY_SEPARATOR . $item)) {
                        $folders[] = $item;
                    }
                }

                sort($folders);

                if (empty($folders)) {
                    echo '<li class="empty">هیچ پوشه‌ای در www یافت نشد 😶</li>';
                } else {
                    foreach ($folders as $folder) {
                        $safeFolder = htmlspecialchars($folder);
                        echo "
                        <li>
                            <a href='./{$safeFolder}/' class='folder-item'>
                                <span class='icon'>📁</span>
                                <div class='details'>
                                    <div class='name'>{$safeFolder}</div>
                                    <div class='path'>{$dir}\\{$safeFolder}</div>
                                </div>
                                <span class='arrow'>→</span>
                            </a>
                        </li>";
                    }
                }
                ?>
            </ul>
        </div>

        <footer>
            Custom Glassy Dark Index • Laragon
        </footer>
    </div>

    <script>
        const search = document.getElementById('search');
        const items = Array.from(document.querySelectorAll('.folder-item'));

        search.addEventListener('input', () => {
            const term = search.value.toLowerCase().trim();
            items.forEach(item => {
                const name = item.querySelector('.name').textContent.toLowerCase();
                item.parentElement.style.display = name.includes(term) ? '' : 'none';
            });
        });

        // Keyboard shortcut
        document.addEventListener('keydown', (e) => {
            if (e.key === '/' && document.activeElement !== search) {
                e.preventDefault();
                search.focus();
            }
        });
    </script>
</body>
</html>