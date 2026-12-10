<?php

    require __DIR__ . '/../src/auth/session.php';
    require __DIR__ . '/../config/db.php';
    start_session();

    if (($_SESSION['loggedin'] ?? false) !== TRUE) {
        $_SESSION['login_error'] = 'Please sign in to continue.';
        header('Location: index.php');
        exit;
    }
    require_password_changed();
    if (($_SESSION['role'] ?? '') !== 'Admin') {
        header('Location: dashboard.php');
        exit;
    }

    $sections = [
        'users'     => ['Manage users',   'admin_dashboard.php?tab=users'],
        'equipment' => ['Equipment',      'admin_equipment.php'],
        'approvals' => ['Approval queue', 'admin_approvals.php'],
        'reports'   => ['Reports',        'admin_dashboard.php?tab=reports'],
    ];
    $tab = 'equipment';

    const STATUSES = ['Available', 'Maintenance', 'Decommissioned'];

    function get_string($key) {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    $per_page = 10;
    $filters  = [
        'q'        => mb_substr(trim(get_string('q')), 0, 100),
        'category' => get_string('category'),
        'status'   => get_string('status'),
    ];
    if (!in_array($filters['status'], STATUSES, true)) {
        $filters['status'] = '';
    }
    $page       = max(1, (int)get_string('page'));
    $pages      = 1;
    $total      = 0;
    $equipment  = [];
    $categories = [];
    $load_error = false;

    function equipment_url($filters, $page = 1) {
        $query = array_filter($filters, 'strlen');
        if ($page > 1) {
            $query['page'] = $page;
        }
        return 'admin_equipment.php' . ($query ? '?' . http_build_query($query) : '');
    }

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT username, role, status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $me = $stmt->fetch();
        if (!$me || $me['role'] !== 'Admin' || $me['status'] !== 'Active') {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account no longer has admin access. Sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($me);

        $categories = $pdo->query('SELECT DISTINCT category FROM equipment ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($filters['category'], $categories, true)) {
            $filters['category'] = '';
        }

        $where  = [];
        $params = [];
        if ($filters['q'] !== '') {
            $where[] = '(e.name LIKE ? OR e.asset_tag LIKE ? OR e.location LIKE ?)';
            $like    = '%' . addcslashes($filters['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if ($filters['category'] !== '') {
            $where[]  = 'e.category = ?';
            $params[] = $filters['category'];
        }
        if ($filters['status'] !== '') {
            $where[]  = 'e.status = ?';
            $params[] = $filters['status'];
        }
        $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM equipment e {$where_sql}");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $per_page));
        $page  = min($page, $pages);

        $stmt = $pdo->prepare(
            "SELECT e.equipment_id, e.name, e.asset_tag, e.category, e.location, e.status,
                    (SELECT COUNT(*) FROM reservations r
                     WHERE r.equipment_id = e.equipment_id
                       AND r.status IN ('Pending', 'Approved') AND r.end_time > ?) AS upcoming
             FROM equipment e {$where_sql}
             ORDER BY e.name LIMIT ? OFFSET ?"
        );
        $position = 1;
        $stmt->bindValue($position++, date('Y-m-d H:i:s'));
        foreach ($params as $value) {
            $stmt->bindValue($position++, $value);
        }
        $stmt->bindValue($position++, $per_page, PDO::PARAM_INT);
        $stmt->bindValue($position, ($page - 1) * $per_page, PDO::PARAM_INT);
        $stmt->execute();
        $equipment = $stmt->fetchAll();
    } catch (\PDOException $e) {
        error_log('Admin equipment DB error: ' . $e->getMessage());
        $load_error = true;
        $me = ['username' => $_SESSION['username'] ?? ''];
    }

    $filtering = $filters['q'] !== '' || $filters['category'] !== '' || $filters['status'] !== '';

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $flash      = $_SESSION['equipment_flash'] ?? null;
    $form_state = $_SESSION['equipment_form'] ?? null;
    unset($_SESSION['equipment_flash'], $_SESSION['equipment_form']);

    $back_query = http_build_query(array_filter($filters, 'strlen') + ($page > 1 ? ['page' => $page] : []));

    $status_colors = [
        'Available'      => 'border-success-800 bg-success-950 text-success-400',
        'Maintenance'    => 'border-warning-800 bg-warning-950 text-warning-400',
        'Decommissioned' => 'border-ink-700 bg-ink-800 text-ink-300',
    ];

    $status_options = [
        'Available'      => 'Can be booked',
        'Maintenance'    => 'Shown, not bookable',
        'Decommissioned' => 'Retired, kept on record',
    ];

    function js_value($value) {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
?>
<!DOCTYPE html>
<html lang="en" class="scheme-dark has-[dialog[open]]:overflow-hidden">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Equipment - Lab Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4.3.3"></script>
    <style type="text/tailwindcss">
        @theme {
            --font-sans: "Inter", ui-sans-serif, system-ui, sans-serif;

            --color-ink-950: #0d1217;
            --color-ink-900: #12181e;
            --color-ink-850: #161d24;
            --color-ink-800: #1b232b;
            --color-ink-700: #2a343e;
            --color-ink-600: #3a4651;
            --color-ink-400: #7d8a97;
            --color-ink-300: #9aa6b2;
            --color-ink-100: #dfe5eb;

            --color-accent-300: #8acbe0;
            --color-accent-400: #62b5d1;
            --color-accent-500: #52a8c6;

            --color-success-400: #6fd09a;
            --color-success-800: #2f5d45;
            --color-success-950: #13241c;

            --color-warning-400: #e6b35c;
            --color-warning-800: #6b5223;
            --color-warning-950: #2a2112;

            --color-danger-400: #ec7a70;
            --color-danger-800: #6e2f2f;
            --color-danger-950: #2a1719;
        }
    </style>
</head>
<body class="min-h-screen bg-ink-950 text-ink-100 antialiased">

    <header class="border-b border-ink-700 bg-ink-850">
        <div class="mx-auto flex max-w-[1600px] flex-wrap items-center gap-x-10 gap-y-3 px-4 py-3 md:py-4">
            <a href="admin_dashboard.php" class="flex items-center gap-3 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-accent-500 text-ink-950" aria-hidden="true">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 3h6"/><path d="M10 3v6.2L4.8 18.6A1.6 1.6 0 0 0 6.2 21h11.6a1.6 1.6 0 0 0 1.4-2.4L14 9.2V3"/><path d="M7.5 15h9"/>
                    </svg>
                </span>
                <span class="text-xl font-bold tracking-tight text-white">Lab Admin</span>
            </a>

            <nav class="order-last -mx-1 flex w-full gap-1 overflow-x-auto px-1 md:order-none md:w-auto" aria-label="Sections">
                <?php foreach ($sections as $key => [$label, $link]): ?>
                    <a href="<?= $link ?>"
                       class="shrink-0 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap transition
                              focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                              md:px-4 md:py-2.5 md:text-base
                              <?= $key === $tab ? 'bg-ink-800 text-accent-400' : 'text-ink-300 hover:bg-ink-800 hover:text-white' ?>"
                       <?= $key === $tab ? 'aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
            </nav>

            <div class="ml-auto flex items-center gap-3">
                <span class="hidden text-sm text-ink-300 sm:inline"><?= htmlspecialchars($me['username']) ?></span>
                <a href="logout.php"
                   class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold whitespace-nowrap text-white transition
                          hover:border-ink-600 hover:bg-ink-800
                          focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Sign out</a>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-[1600px] px-4 py-8 sm:py-10">

        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-3xl font-bold tracking-tight text-white">Equipment</h1>
                <p class="mt-2 text-ink-300">Available items appear in the booking catalog. Decommissioned items are retired but kept on record.</p>
            </div>
            <button type="button" id="open-add-equipment"
                    class="inline-flex shrink-0 cursor-pointer items-center gap-2 self-start rounded-lg bg-accent-500 px-5 py-3 text-base font-semibold whitespace-nowrap text-ink-950 transition sm:self-auto
                           hover:bg-accent-400
                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-950">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 5v14"/><path d="M5 12h14"/>
                </svg>
                Add equipment
            </button>
        </div>

        <?php if ($flash): ?>
            <p role="status"
               class="mt-6 rounded-xl border px-4 py-3
                      <?= $flash['type'] === 'success' ? 'border-success-800 bg-success-950 text-success-400' : 'border-danger-800 bg-danger-950 text-danger-400' ?>">
                <?= htmlspecialchars($flash['text']) ?>
            </p>
        <?php endif; ?>

        <?php if ($load_error): ?>
            <p role="alert" class="mt-6 rounded-xl border border-danger-800 bg-danger-950 px-4 py-3 text-danger-400">
                Couldn't load the equipment list. Check that MySQL is running, then reload the page.
            </p>
        <?php endif; ?>

        <form method="GET" action="admin_equipment.php" role="search" aria-label="Filter equipment"
              class="mt-6 flex flex-col gap-3 text-sm md:flex-row md:items-center md:text-base">
            <div class="relative min-w-0 flex-1">
                <svg class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>
                </svg>
                <input type="search" name="q" value="<?= htmlspecialchars($filters['q']) ?>" maxlength="100"
                       placeholder="Search name, asset tag or location" aria-label="Search by name, asset tag or location"
                       class="block w-full rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-3 pl-10 text-white placeholder:text-ink-400 transition
                              hover:border-ink-600
                              focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
            </div>

            <div class="grid grid-cols-2 gap-3 md:flex">
                <div class="relative">
                    <select name="category" aria-label="Filter by category" data-auto-submit
                            class="block w-full cursor-pointer appearance-none rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-10 pl-3 text-white transition md:w-52
                                   hover:border-ink-600
                                   focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $option): ?>
                            <option value="<?= htmlspecialchars($option) ?>" <?= $filters['category'] === $option ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <svg class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m6 9 6 6 6-6"/>
                    </svg>
                </div>

                <div class="relative">
                    <select name="status" aria-label="Filter by status" data-auto-submit
                            class="block w-full cursor-pointer appearance-none rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-10 pl-3 text-white transition md:w-48
                                   hover:border-ink-600
                                   focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                        <option value="">All statuses</option>
                        <?php foreach (STATUSES as $option): ?>
                            <option value="<?= $option ?>" <?= $filters['status'] === $option ? 'selected' : '' ?>><?= $option ?></option>
                        <?php endforeach; ?>
                    </select>
                    <svg class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m6 9 6 6 6-6"/>
                    </svg>
                </div>
            </div>

            <div class="flex items-center gap-4">
                <button type="submit"
                        class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2.5 font-semibold whitespace-nowrap text-white transition
                               hover:border-ink-600 hover:bg-ink-800
                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Search</button>
                <?php if ($filtering): ?>
                    <a href="admin_equipment.php"
                       class="font-semibold whitespace-nowrap text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear filters</a>
                <?php endif; ?>
            </div>
        </form>

        <div class="mt-4 overflow-hidden rounded-2xl border border-ink-700 bg-ink-850">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px] text-left text-sm md:text-base">
                    <thead class="bg-ink-800 text-ink-300">
                        <tr>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Asset tag</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Name</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Category</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Location</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Status</th>
                            <th scope="col" class="px-5 py-3.5 text-right font-medium whitespace-nowrap">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$equipment && !$load_error): ?>
                            <tr class="border-t border-ink-700">
                                <td colspan="6" class="px-5 py-10 text-center text-ink-300">
                                    <?php if ($filtering): ?>
                                        No equipment matches your search.
                                        <a href="admin_equipment.php"
                                           class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear filters</a>
                                    <?php else: ?>
                                        No equipment yet. Add the first item to open the booking catalog.
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($equipment as $item): ?>
                            <tr class="border-t border-ink-700 transition-colors hover:bg-ink-800/40">
                                <td class="px-5 py-4 whitespace-nowrap text-ink-300"><?= htmlspecialchars($item['asset_tag']) ?></td>
                                <td class="px-5 py-4 font-semibold text-white"><?= htmlspecialchars($item['name']) ?></td>
                                <td class="px-5 py-4"><?= htmlspecialchars($item['category']) ?></td>
                                <td class="px-5 py-4 text-ink-300"><?= htmlspecialchars($item['location']) ?></td>
                                <td class="px-5 py-4">
                                    <span class="inline-flex items-center rounded-full border px-3 py-0.5 text-xs font-semibold whitespace-nowrap md:text-sm <?= $status_colors[$item['status']] ?? $status_colors['Decommissioned'] ?>">
                                        <?= htmlspecialchars($item['status']) ?>
                                    </span>
                                </td>
                                <td class="px-5 py-4 text-right">
                                    <button type="button" data-edit-equipment="<?= (int)$item['equipment_id'] ?>"
                                            aria-label="Edit <?= htmlspecialchars($item['name']) ?>"
                                            class="inline-flex cursor-pointer items-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-1.5 text-sm font-semibold whitespace-nowrap text-white transition
                                                   hover:border-ink-600 hover:bg-ink-800
                                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Edit</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if (!$load_error && $total > 0): ?>
            <?php
                $first = ($page - 1) * $per_page + 1;
                $last  = $first + count($equipment) - 1;
            ?>
            <div class="mt-4 flex flex-col gap-3 text-sm text-ink-300 sm:flex-row sm:items-center sm:justify-between md:text-base">
                <p>Showing <?= $first ?>–<?= $last ?> of <?= $total ?> <?= $total === 1 ? 'item' : 'items' ?></p>

                <?php if ($pages > 1): ?>
                    <nav aria-label="Pages" class="flex items-center gap-2">
                        <?php if ($page > 1): ?>
                            <a href="<?= htmlspecialchars(equipment_url($filters, $page - 1)) ?>" rel="prev"
                               class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold text-white transition
                                      hover:border-ink-600 hover:bg-ink-800
                                      focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Previous</a>
                        <?php else: ?>
                            <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 text-sm font-semibold text-ink-400 opacity-50">Previous</span>
                        <?php endif; ?>

                        <span class="px-2 whitespace-nowrap" aria-current="page">Page <?= $page ?> of <?= $pages ?></span>

                        <?php if ($page < $pages): ?>
                            <a href="<?= htmlspecialchars(equipment_url($filters, $page + 1)) ?>" rel="next"
                               class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold text-white transition
                                      hover:border-ink-600 hover:bg-ink-800
                                      focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Next</a>
                        <?php else: ?>
                            <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 text-sm font-semibold text-ink-400 opacity-50">Next</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <dialog id="equipment-dialog" aria-labelledby="equipment-dialog-title"
                class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-[40rem] rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                       backdrop:bg-ink-950/70 backdrop:backdrop-blur-sm">
            <form id="equipment-form" action="process_equipment.php" method="POST" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" id="equipment-action" value="create">
                <input type="hidden" name="equipment_id" id="equipment-id" value="">
                <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">

                <div class="flex items-start justify-between gap-4 border-b border-ink-700 px-5 pt-6 pb-5 sm:px-7 sm:pt-7 sm:pb-6">
                    <div>
                        <h2 id="equipment-dialog-title" class="text-2xl font-bold tracking-tight text-white">Add equipment</h2>
                        <p id="equipment-dialog-subtitle" class="mt-1 text-ink-300"></p>
                    </div>
                    <button type="button" data-close-dialog aria-label="Close"
                            class="-mt-1 -mr-2 grid size-9 shrink-0 cursor-pointer place-items-center rounded-lg text-ink-300 transition
                                   hover:bg-ink-800 hover:text-white
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true">
                            <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                        </svg>
                    </button>
                </div>

                <div class="space-y-5 px-5 py-6 sm:px-7">
                    <div>
                        <label for="equipment-name" class="mb-2 block font-semibold text-white">Equipment name</label>
                        <input type="text" id="equipment-name" name="name" placeholder="Confocal Microscope"
                               maxlength="100" autocomplete="off" aria-describedby="equipment-name-error"
                               class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white placeholder:text-ink-400 transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                      aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                        <p id="equipment-name-error" class="mt-2 text-sm text-danger-400" hidden></p>
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label for="equipment-asset_tag" class="mb-2 block font-semibold text-white">Asset tag</label>
                            <input type="text" id="equipment-asset_tag" name="asset_tag" placeholder="LAB-0006"
                                   maxlength="50" autocomplete="off" spellcheck="false" aria-describedby="equipment-asset_tag-hint equipment-asset_tag-error"
                                   class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white uppercase placeholder:text-ink-400 placeholder:normal-case transition
                                          hover:border-ink-600
                                          focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                          aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                            <p id="equipment-asset_tag-hint" class="mt-2 text-sm text-ink-400">Unique. Saved in capitals.</p>
                            <p id="equipment-asset_tag-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </div>

                        <div>
                            <label for="equipment-category" class="mb-2 block font-semibold text-white">Category</label>
                            <input type="text" id="equipment-category" name="category" placeholder="Microscopy" list="category-suggestions"
                                   maxlength="50" autocomplete="off" aria-describedby="equipment-category-error"
                                   class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white placeholder:text-ink-400 transition
                                          hover:border-ink-600
                                          focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                          aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                            <datalist id="category-suggestions">
                                <?php foreach ($categories as $option): ?>
                                    <option value="<?= htmlspecialchars($option) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <p id="equipment-category-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </div>
                    </div>

                    <div>
                        <label for="equipment-location" class="mb-2 block font-semibold text-white">Location</label>
                        <input type="text" id="equipment-location" name="location" placeholder="Lab A - Room 101"
                               maxlength="100" autocomplete="off" aria-describedby="equipment-location-error"
                               class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white placeholder:text-ink-400 transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                      aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                        <p id="equipment-location-error" class="mt-2 text-sm text-danger-400" hidden></p>
                    </div>

                    <fieldset id="equipment-status-field" class="min-w-0" hidden>
                        <legend class="mb-2 block font-semibold text-white">Status</legend>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <?php foreach ($status_options as $value => $detail): ?>
                                <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-ink-700 px-4 py-3.5 transition
                                              hover:border-ink-600
                                              has-[:checked]:border-accent-500 has-[:checked]:bg-ink-800
                                              has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-accent-500/30">
                                    <input type="radio" name="status" value="<?= $value ?>" <?= $value === 'Available' ? 'checked' : '' ?>
                                           class="size-5 shrink-0 cursor-[inherit] appearance-none rounded-full border-2 border-ink-600 transition
                                                  checked:border-accent-400 checked:bg-accent-400 checked:shadow-[inset_0_0_0_3px_var(--color-ink-800)]
                                                  focus:outline-none">
                                    <span class="min-w-0">
                                        <span class="block font-semibold text-white"><?= $value ?></span>
                                        <span class="block text-sm text-ink-300"><?= $detail ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p id="equipment-status-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        <p id="equipment-status-note" class="mt-3 text-sm text-warning-400" aria-live="polite" hidden></p>
                    </fieldset>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-3 border-t border-ink-700 px-5 py-5 sm:px-7">
                    <button type="button" data-close-dialog
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-5 py-3 text-base font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                    <button type="submit" id="equipment-submit"
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-5 py-3 text-base font-semibold whitespace-nowrap text-ink-950 transition
                                   hover:bg-accent-400
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Save equipment</button>
                </div>
            </form>
        </dialog>

        <script>
            (function () {
                const EQUIPMENT = <?= js_value((object)array_column($equipment, null, 'equipment_id')) ?>;

                const MODES = {
                    create: { title: 'Add equipment',  submit: 'Save equipment' },
                    update: { title: 'Edit equipment', submit: 'Save changes' },
                };
                const FIELDS = ['name', 'asset_tag', 'category', 'location', 'status'];

                const dialog      = document.getElementById('equipment-dialog');
                const form        = document.getElementById('equipment-form');
                const actionInput = document.getElementById('equipment-action');
                const idInput     = document.getElementById('equipment-id');
                const subtitle    = document.getElementById('equipment-dialog-subtitle');
                const statusField = document.getElementById('equipment-status-field');
                const statusNote  = document.getElementById('equipment-status-note');

                let upcoming = 0;

                function field(name) {
                    return document.getElementById('equipment-' + name);
                }

                function checkStatus(value) {
                    const radios = Array.from(form.querySelectorAll('input[name="status"]'));
                    const match  = radios.find(function (r) { return r.value === value; })
                                || radios.find(function (r) { return r.value === 'Available'; });
                    match.checked = true;
                }

                function selectedStatus() {
                    const checked = form.querySelector('input[name="status"]:checked');
                    return checked ? checked.value : '';
                }

                function updateStatusNote() {
                    const show = actionInput.value === 'update' && upcoming > 0 && selectedStatus() !== 'Available';
                    // Admins can reject pending requests, but only the requester can cancel an approved booking.
                    statusNote.textContent = !show ? '' : upcoming === 1
                        ? '1 upcoming booking stays as it is. If it\'s pending, you can reject it in the approval queue after saving.'
                          + ' If it\'s approved, only its requester can cancel it, before it starts.'
                        : upcoming + ' upcoming bookings stay as they are. You can reject pending ones in the approval queue after saving.'
                          + ' Only their requesters can cancel approved ones, before they start.';
                    statusNote.hidden = !show;
                }

                function showErrors(errors) {
                    FIELDS.forEach(function (name) {
                        const message = errors[name] || '';
                        const box     = document.getElementById('equipment-' + name + '-error');
                        const input   = field(name);
                        box.textContent = message;
                        box.hidden = !message;
                        if (input) {
                            if (message) input.setAttribute('aria-invalid', 'true');
                            else input.removeAttribute('aria-invalid');
                        }
                    });
                    document.getElementById('equipment-asset_tag-hint').hidden = !!errors.asset_tag;
                }

                function openForm(mode, values, errors) {
                    const isUpdate = mode === 'update';
                    const saved    = isUpdate ? EQUIPMENT[values.equipment_id] : null;
                    upcoming = saved ? Number(saved.upcoming) : 0;

                    form.reset();
                    actionInput.value = mode;
                    idInput.value     = isUpdate ? values.equipment_id : '';
                    ['name', 'asset_tag', 'category', 'location'].forEach(function (name) {
                        field(name).value = values[name] || '';
                    });
                    checkStatus(values.status);

                    statusField.hidden   = !isUpdate;
                    statusField.disabled = !isUpdate;

                    document.getElementById('equipment-dialog-title').textContent = MODES[mode].title;
                    document.getElementById('equipment-submit').textContent       = MODES[mode].submit;
                    subtitle.textContent = isUpdate
                        ? (saved ? saved.asset_tag : values.asset_tag) + ' · '
                          + (upcoming === 0 ? 'No upcoming bookings' : upcoming + (upcoming === 1 ? ' upcoming booking' : ' upcoming bookings'))
                        : 'It starts as Available and appears in the booking catalog straight away.';

                    showErrors(errors || {});
                    updateStatusNote();
                    dialog.showModal();

                    const firstInvalid = form.querySelector('[aria-invalid="true"]');
                    (firstInvalid || field('name')).focus();
                }

                document.getElementById('open-add-equipment').addEventListener('click', function () {
                    openForm('create', {}, {});
                });

                document.querySelectorAll('[data-edit-equipment]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        openForm('update', EQUIPMENT[button.dataset.editEquipment], {});
                    });
                });

                document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        button.closest('dialog').close();
                    });
                });

                form.querySelectorAll('input[name="status"]').forEach(function (radio) {
                    radio.addEventListener('change', updateStatusNote);
                });

                ['name', 'asset_tag', 'category', 'location'].forEach(function (name) {
                    field(name).addEventListener('input', function () {
                        field(name).removeAttribute('aria-invalid');
                    });
                });

                form.addEventListener('submit', function (e) {
                    const errors = {};
                    const value  = function (name) { return field(name).value.trim(); };

                    if (value('name') === '') errors.name = 'Enter the equipment name.';

                    if (value('asset_tag') === '') {
                        errors.asset_tag = 'Enter the asset tag.';
                    } else if (!/^[A-Za-z0-9][A-Za-z0-9.\/_-]{0,49}$/.test(value('asset_tag'))) {
                        errors.asset_tag = 'Use up to 50 letters, numbers, dots, dashes, slashes or underscores.';
                    }

                    if (value('category') === '') errors.category = 'Enter a category.';
                    if (value('location') === '') errors.location = 'Enter where the equipment is kept.';

                    if (Object.keys(errors).length > 0) {
                        e.preventDefault();
                        showErrors(errors);
                        form.querySelector('[aria-invalid="true"]').focus();
                    }
                });

                document.querySelectorAll('[data-auto-submit]').forEach(function (select) {
                    select.addEventListener('change', function () {
                        select.form.requestSubmit();
                    });
                });

                const reopen = <?= js_value($form_state) ?>;
                if (reopen) {
                    openForm(reopen.mode, reopen.values, reopen.errors);
                }
            })();
        </script>

    </main>

</body>
</html>
