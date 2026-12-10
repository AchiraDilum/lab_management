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
    $tab = 'approvals';

    const STATUSES = ['Pending', 'Approved', 'Rejected', 'Cancelled'];

    function get_string($key) {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    function request_label($id) {
        return sprintf('R-%03d', $id);
    }

    function describe_range($start, $end) {
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('D j M, H:i') . '–' . $end->format('H:i');
        }
        return $start->format('D j M H:i') . ' – ' . $end->format('D j M H:i');
    }

    function describe_minutes($minutes) {
        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . ($hours === 1 ? ' hr' : ' hrs');
        }
        if ($rest > 0) {
            $parts[] = $rest . ' min';
        }
        return implode(' ', $parts);
    }

    // "Pending" is the default view, so it never appears in the URL; "all" shows every status.
    $per_page = 10;
    $filters  = [
        'q'      => mb_substr(trim(get_string('q')), 0, 100),
        'status' => get_string('status'),
    ];
    if ($filters['status'] !== 'all' && !in_array($filters['status'], STATUSES, true)) {
        $filters['status'] = '';
    }
    $status_view = $filters['status'] === '' ? 'Pending' : $filters['status'];
    $page        = max(1, (int)get_string('page'));
    $pages       = 1;
    $total       = 0;
    $requests    = [];
    $counts      = [];
    $clashes     = [];
    $load_error  = false;

    function approvals_url($filters, $page = 1) {
        $query = array_filter($filters, 'strlen');
        if ($page > 1) {
            $query['page'] = $page;
        }
        return 'admin_approvals.php' . ($query ? '?' . http_build_query($query) : '');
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

        $counts = $pdo->query('SELECT status, COUNT(*) FROM reservations GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

        $where  = [];
        $params = [];
        if ($status_view !== 'all') {
            $where[]  = 'r.status = ?';
            $params[] = $status_view;
        }
        if ($filters['q'] !== '') {
            $where[] = '(u.username LIKE ? OR e.name LIKE ? OR e.asset_tag LIKE ?)';
            $like    = '%' . addcslashes($filters['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $from_sql  = 'FROM reservations r
                      JOIN users u ON u.user_id = r.user_id
                      JOIN equipment e ON e.equipment_id = r.equipment_id';

        $stmt = $pdo->prepare("SELECT COUNT(*) {$from_sql} {$where_sql}");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $per_page));
        $page  = min($page, $pages);

        // Pending requests are most urgent when they start soonest; reviewed ones read best newest first.
        $order_sql = $status_view === 'Pending' ? 'r.start_time, r.reservation_id' : 'r.reservation_id DESC';

        $stmt = $pdo->prepare(
            "SELECT r.reservation_id, r.start_time, r.end_time, r.purpose, r.status, r.rejection_reason,
                    r.created_at, r.reviewed_at, r.cancelled_at,
                    u.username, u.role, u.status AS user_status,
                    e.name AS equipment_name, e.asset_tag, e.status AS equipment_status,
                    rv.username AS reviewer,
                    (SELECT a.reservation_id FROM reservations a
                     WHERE a.equipment_id = r.equipment_id AND a.status = 'Approved'
                       AND a.start_time < r.end_time AND a.end_time > r.start_time
                     ORDER BY a.start_time LIMIT 1) AS clash_id,
                    (SELECT COUNT(*) FROM reservations p
                     WHERE p.equipment_id = r.equipment_id AND p.status = 'Pending'
                       AND p.reservation_id <> r.reservation_id
                       AND p.start_time < r.end_time AND p.end_time > r.start_time) AS competing
             {$from_sql}
             LEFT JOIN users rv ON rv.user_id = r.reviewed_by
             {$where_sql}
             ORDER BY {$order_sql} LIMIT ? OFFSET ?"
        );
        $position = 1;
        foreach ($params as $value) {
            $stmt->bindValue($position++, $value);
        }
        $stmt->bindValue($position++, $per_page, PDO::PARAM_INT);
        $stmt->bindValue($position, ($page - 1) * $per_page, PDO::PARAM_INT);
        $stmt->execute();
        $requests = $stmt->fetchAll();

        $clash_ids = array_values(array_unique(array_filter(array_map(function ($row) {
            return $row['status'] === 'Pending' ? (int)$row['clash_id'] : 0;
        }, $requests))));
        if ($clash_ids) {
            $marks = implode(', ', array_fill(0, count($clash_ids), '?'));
            $stmt  = $pdo->prepare("SELECT reservation_id, start_time, end_time FROM reservations WHERE reservation_id IN ({$marks})");
            $stmt->execute($clash_ids);
            foreach ($stmt->fetchAll() as $row) {
                $clashes[(int)$row['reservation_id']] = $row;
            }
        }
    } catch (\PDOException $e) {
        error_log('Approval queue DB error: ' . $e->getMessage());
        $load_error = true;
        $me = ['username' => $_SESSION['username'] ?? ''];
    }

    $filtering = $filters['q'] !== '' || $filters['status'] !== '';

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $flash      = $_SESSION['approvals_flash'] ?? null;
    $form_state = $_SESSION['approvals_form'] ?? null;
    unset($_SESSION['approvals_flash'], $_SESSION['approvals_form']);

    $back_query = http_build_query(array_filter($filters, 'strlen') + ($page > 1 ? ['page' => $page] : []));

    $now = new DateTimeImmutable();

    // Work out, for each row, what the table shows and what the dialogs need.
    $rows         = [];
    $dialog_data  = [];
    foreach ($requests as $row) {
        $id    = (int)$row['reservation_id'];
        $start = new DateTimeImmutable($row['start_time']);
        $end   = new DateTimeImmutable($row['end_time']);

        $blocks = [];
        $notes  = [];
        if ($row['status'] === 'Pending') {
            if ($row['clash_id'] && isset($clashes[(int)$row['clash_id']])) {
                $clash    = $clashes[(int)$row['clash_id']];
                $blocks[] = sprintf('Clashes with approved %s (%s)', request_label($clash['reservation_id']),
                    describe_range(new DateTimeImmutable($clash['start_time']), new DateTimeImmutable($clash['end_time'])));
            }
            if ($row['equipment_status'] === 'Maintenance') {
                $blocks[] = 'Equipment is under maintenance';
            } elseif ($row['equipment_status'] === 'Decommissioned') {
                $blocks[] = 'Equipment is decommissioned';
            }
            if ($start <= $now) {
                $blocks[] = 'Start time has passed';
            }
            if ($row['user_status'] !== 'Active') {
                $blocks[] = "Requester's account is deactivated";
            }
            $competing = (int)$row['competing'];
            if ($competing > 0) {
                $notes[] = $competing === 1 ? 'Overlaps 1 other pending request' : "Overlaps {$competing} other pending requests";
            }

            $dialog_data[$id] = [
                'label'     => request_label($id),
                'summary'   => sprintf('%s for %s, %s', $row['equipment_name'], $row['username'], describe_range($start, $end)),
                'competing' => $competing,
            ];
        }

        $rows[] = $row + [
            'id'       => $id,
            'label'    => request_label($id),
            'range'    => describe_range($start, $end),
            'duration' => describe_minutes(intdiv($end->getTimestamp() - $start->getTimestamp(), 60)),
            'created'  => (new DateTimeImmutable($row['created_at']))->format('j M, H:i'),
            'reviewed' => $row['reviewed_at'] ? (new DateTimeImmutable($row['reviewed_at']))->format('j M, H:i') : null,
            'cancelled' => $row['cancelled_at'] ? (new DateTimeImmutable($row['cancelled_at']))->format('j M, H:i') : null,
            'blocks'   => $blocks,
            'notes'    => $notes,
        ];
    }

    $role_colors = [
        'Admin'      => 'text-role-admin',
        'Researcher' => 'text-role-researcher',
        'Student'    => 'text-role-student',
    ];

    $status_colors = [
        'Pending'   => 'border-warning-800 bg-warning-950 text-warning-400',
        'Approved'  => 'border-success-800 bg-success-950 text-success-400',
        'Rejected'  => 'border-danger-800 bg-danger-950 text-danger-400',
        'Cancelled' => 'border-ink-700 bg-ink-800 text-ink-300',
    ];

    $all_count = array_sum($counts);

    function js_value($value) {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
?>
<!DOCTYPE html>
<html lang="en" class="scheme-dark has-[dialog[open]]:overflow-hidden">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Approval queue - Lab Admin</title>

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

            --color-danger-300: #f29c94;
            --color-danger-400: #ec7a70;
            --color-danger-800: #6e2f2f;
            --color-danger-950: #2a1719;

            --color-role-admin: #b294f2;
            --color-role-researcher: #e6b35c;
            --color-role-student: #6fd09a;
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

        <div>
            <h1 class="text-3xl font-bold tracking-tight text-white">Approval queue</h1>
            <p class="mt-2 text-ink-300">Review booking requests, soonest first. Approving a request blocks that time for everyone else.</p>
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
                Couldn't load the requests. Check that MySQL is running, then reload the page.
            </p>
        <?php endif; ?>

        <form method="GET" action="admin_approvals.php" role="search" aria-label="Filter requests"
              class="mt-6 flex flex-col gap-3 text-sm md:flex-row md:items-center md:text-base">
            <div class="relative min-w-0 flex-1">
                <svg class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>
                </svg>
                <input type="search" name="q" value="<?= htmlspecialchars($filters['q']) ?>" maxlength="100"
                       placeholder="Search requester, equipment or asset tag" aria-label="Search by requester, equipment name or asset tag"
                       class="block w-full rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-3 pl-10 text-white placeholder:text-ink-400 transition
                              hover:border-ink-600
                              focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
            </div>

            <div class="relative">
                <select name="status" aria-label="Filter by status" data-auto-submit
                        class="block w-full cursor-pointer appearance-none rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-10 pl-3 text-white transition md:w-56
                               hover:border-ink-600
                               focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                    <?php foreach (STATUSES as $option): ?>
                        <option value="<?= $option === 'Pending' ? '' : $option ?>" <?= $status_view === $option ? 'selected' : '' ?>>
                            <?= $option ?> (<?= (int)($counts[$option] ?? 0) ?>)
                        </option>
                    <?php endforeach; ?>
                    <option value="all" <?= $status_view === 'all' ? 'selected' : '' ?>>All requests (<?= (int)$all_count ?>)</option>
                </select>
                <svg class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m6 9 6 6 6-6"/>
                </svg>
            </div>

            <div class="flex items-center gap-4">
                <button type="submit"
                        class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2.5 font-semibold whitespace-nowrap text-white transition
                               hover:border-ink-600 hover:bg-ink-800
                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Search</button>
                <?php if ($filtering): ?>
                    <a href="admin_approvals.php"
                       class="font-semibold whitespace-nowrap text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Back to pending</a>
                <?php endif; ?>
            </div>
        </form>

        <div class="mt-4 overflow-hidden rounded-2xl border border-ink-700 bg-ink-850">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1080px] text-left text-sm md:text-base">
                    <thead class="bg-ink-800 text-ink-300">
                        <tr>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Request</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Requester</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Equipment</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">When</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Purpose</th>
                            <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Status</th>
                            <th scope="col" class="px-5 py-3.5 text-right font-medium whitespace-nowrap">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$rows && !$load_error): ?>
                            <tr class="border-t border-ink-700">
                                <td colspan="7" class="px-5 py-10 text-center text-ink-300">
                                    <?php if ($filters['q'] !== ''): ?>
                                        No requests match your search.
                                        <a href="<?= htmlspecialchars(approvals_url(['status' => $filters['status']])) ?>"
                                           class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear search</a>
                                    <?php elseif ($status_view === 'Pending'): ?>
                                        Nothing waiting for review. New booking requests appear here.
                                    <?php else: ?>
                                        No <?= $status_view === 'all' ? '' : strtolower($status_view) . ' ' ?>requests yet.
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($rows as $row): ?>
                            <tr class="border-t border-ink-700 align-top transition-colors hover:bg-ink-800/40">
                                <td class="px-5 py-4 whitespace-nowrap">
                                    <span class="font-semibold text-white"><?= $row['label'] ?></span>
                                    <span class="block text-xs text-ink-400 md:text-sm">Sent <?= $row['created'] ?></span>
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap">
                                    <span class="font-semibold text-white"><?= htmlspecialchars($row['username']) ?></span>
                                    <span class="block text-xs md:text-sm <?= $role_colors[$row['role']] ?? 'text-ink-300' ?>"><?= htmlspecialchars($row['role']) ?></span>
                                </td>
                                <td class="px-5 py-4">
                                    <span class="font-semibold text-white"><?= htmlspecialchars($row['equipment_name']) ?></span>
                                    <span class="block text-xs text-ink-400 md:text-sm"><?= htmlspecialchars($row['asset_tag']) ?></span>
                                </td>
                                <td class="px-5 py-4 whitespace-nowrap">
                                    <span class="text-white"><?= htmlspecialchars($row['range']) ?></span>
                                    <span class="block text-xs text-ink-400 md:text-sm"><?= htmlspecialchars($row['duration']) ?></span>
                                </td>
                                <td class="max-w-xs px-5 py-4">
                                    <p class="line-clamp-2 text-ink-100" title="<?= htmlspecialchars($row['purpose']) ?>"><?= htmlspecialchars($row['purpose']) ?></p>
                                </td>
                                <td class="px-5 py-4" id="status-<?= $row['id'] ?>">
                                    <span class="inline-flex items-center rounded-full border px-3 py-0.5 text-xs font-semibold whitespace-nowrap md:text-sm <?= $status_colors[$row['status']] ?? $status_colors['Cancelled'] ?>">
                                        <?= htmlspecialchars($row['status']) ?>
                                    </span>

                                    <?php if ($row['status'] === 'Pending'): ?>
                                        <ul class="mt-2 space-y-1 text-xs md:text-sm">
                                            <?php foreach ($row['blocks'] as $text): ?>
                                                <li class="text-danger-400"><?= htmlspecialchars($text) ?></li>
                                            <?php endforeach; ?>
                                            <?php foreach ($row['notes'] as $text): ?>
                                                <li class="text-warning-400"><?= htmlspecialchars($text) ?></li>
                                            <?php endforeach; ?>
                                            <?php if (!$row['blocks']): ?>
                                                <li class="text-success-400">Ready to approve</li>
                                            <?php endif; ?>
                                        </ul>
                                    <?php elseif ($row['status'] === 'Cancelled'): ?>
                                        <span class="mt-2 block text-xs whitespace-nowrap text-ink-400 md:text-sm">
                                            by requester<?= $row['cancelled'] ? ' · ' . $row['cancelled'] : '' ?>
                                        </span>
                                        <?php if ($row['reviewed']): ?>
                                            <span class="block text-xs whitespace-nowrap text-ink-400 md:text-sm">
                                                after approval by <?= htmlspecialchars($row['reviewer'] ?? 'unknown') ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php elseif ($row['reviewed']): ?>
                                        <span class="mt-2 block text-xs whitespace-nowrap text-ink-400 md:text-sm">
                                            by <?= htmlspecialchars($row['reviewer'] ?? 'unknown') ?> · <?= $row['reviewed'] ?>
                                        </span>
                                    <?php endif; ?>

                                    <?php if ($row['status'] === 'Rejected' && $row['rejection_reason'] !== null): ?>
                                        <p class="mt-1 max-w-xs text-xs text-ink-300 md:text-sm">“<?= htmlspecialchars($row['rejection_reason']) ?>”</p>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-4 text-right whitespace-nowrap">
                                    <?php if ($row['status'] === 'Pending'): ?>
                                        <div class="inline-flex gap-2">
                                            <button type="button" data-approve="<?= $row['id'] ?>"
                                                    aria-label="Approve <?= $row['label'] ?>" aria-describedby="status-<?= $row['id'] ?>"
                                                    <?= $row['blocks'] ? 'disabled' : '' ?>
                                                    class="inline-flex cursor-pointer items-center rounded-lg bg-accent-500 px-4 py-1.5 text-sm font-semibold whitespace-nowrap text-ink-950 transition
                                                           hover:bg-accent-400
                                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850
                                                           disabled:cursor-not-allowed disabled:bg-ink-700 disabled:text-ink-400">Approve</button>
                                            <button type="button" data-reject="<?= $row['id'] ?>"
                                                    aria-label="Reject <?= $row['label'] ?>"
                                                    class="inline-flex cursor-pointer items-center rounded-lg border border-danger-800 bg-ink-900 px-4 py-1.5 text-sm font-semibold whitespace-nowrap text-danger-400 transition
                                                           hover:border-danger-400 hover:bg-danger-950
                                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400">Reject</button>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-ink-400" aria-label="No action">—</span>
                                    <?php endif; ?>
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
                $last  = $first + count($rows) - 1;
            ?>
            <div class="mt-4 flex flex-col gap-3 text-sm text-ink-300 sm:flex-row sm:items-center sm:justify-between md:text-base">
                <p>Showing <?= $first ?>–<?= $last ?> of <?= $total ?> <?= $total === 1 ? 'request' : 'requests' ?></p>

                <?php if ($pages > 1): ?>
                    <nav aria-label="Pages" class="flex items-center gap-2">
                        <?php if ($page > 1): ?>
                            <a href="<?= htmlspecialchars(approvals_url($filters, $page - 1)) ?>" rel="prev"
                               class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold text-white transition
                                      hover:border-ink-600 hover:bg-ink-800
                                      focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Previous</a>
                        <?php else: ?>
                            <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 text-sm font-semibold text-ink-400 opacity-50">Previous</span>
                        <?php endif; ?>

                        <span class="px-2 whitespace-nowrap" aria-current="page">Page <?= $page ?> of <?= $pages ?></span>

                        <?php if ($page < $pages): ?>
                            <a href="<?= htmlspecialchars(approvals_url($filters, $page + 1)) ?>" rel="next"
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

        <dialog id="approve-dialog" aria-labelledby="approve-dialog-title"
                class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                       backdrop:bg-ink-950/60">
            <form action="process_approval.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="reservation_id" id="approve-id" value="">
                <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">

                <div class="px-6 pt-6 pb-5">
                    <h2 id="approve-dialog-title" class="text-xl font-bold tracking-tight text-white">
                        Approve <span id="approve-label"></span>?
                    </h2>
                    <p id="approve-summary" class="mt-2 text-white"></p>
                    <p class="mt-2 text-ink-300">This time is then blocked for everyone else. There's no undo.</p>
                    <p id="approve-competing" class="mt-3 text-sm text-warning-400" hidden></p>
                </div>

                <div class="flex flex-wrap justify-end gap-3 border-t border-ink-700 px-6 py-4">
                    <button type="button" data-close-dialog
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                    <button type="submit"
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-ink-950 transition
                                   hover:bg-accent-400
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Approve request</button>
                </div>
            </form>
        </dialog>

        <dialog id="reject-dialog" aria-labelledby="reject-dialog-title"
                class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                       backdrop:bg-ink-950/60">
            <form id="reject-form" action="process_approval.php" method="POST" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="reservation_id" id="reject-id" value="">
                <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">

                <div class="px-6 pt-6 pb-5">
                    <h2 id="reject-dialog-title" class="text-xl font-bold tracking-tight text-white">
                        Reject <span id="reject-label"></span>?
                    </h2>
                    <p id="reject-summary" class="mt-2 text-white"></p>

                    <label for="reject-reason" class="mt-5 mb-2 block font-semibold text-white">Reason for rejecting</label>
                    <textarea id="reject-reason" name="reason" rows="3" maxlength="500"
                              placeholder="Microscope training is required before booking."
                              aria-describedby="reject-reason-hint reject-reason-error"
                              class="block w-full resize-y rounded-lg border border-ink-700 bg-ink-800 px-3 py-2.5 text-base text-white placeholder:text-ink-400 transition
                                     hover:border-ink-600
                                     focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                     aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"></textarea>
                    <p id="reject-reason-hint" class="mt-2 text-sm text-ink-400">Required. The requester will see this.</p>
                    <p id="reject-reason-error" class="mt-2 text-sm text-danger-400" hidden></p>
                </div>

                <div class="flex flex-wrap justify-end gap-3 border-t border-ink-700 px-6 py-4">
                    <button type="button" data-close-dialog
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                    <button type="submit"
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-danger-400 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-ink-950 transition
                                   hover:bg-danger-300
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Reject request</button>
                </div>
            </form>
        </dialog>

        <script>
            (function () {
                const REQUESTS = <?= js_value((object)$dialog_data) ?>;

                const approveBox = document.getElementById('approve-dialog');
                const rejectBox  = document.getElementById('reject-dialog');
                const rejectForm = document.getElementById('reject-form');
                const reason     = document.getElementById('reject-reason');
                const reasonHint = document.getElementById('reject-reason-hint');
                const reasonErr  = document.getElementById('reject-reason-error');

                function describe(id) {
                    return REQUESTS[id] || { label: 'R-' + String(id).padStart(3, '0'), summary: '', competing: 0 };
                }

                function showReasonError(message) {
                    reasonErr.textContent = message || '';
                    reasonErr.hidden  = !message;
                    reasonHint.hidden = !!message;
                    if (message) reason.setAttribute('aria-invalid', 'true');
                    else reason.removeAttribute('aria-invalid');
                }

                function openApprove(id) {
                    const request = describe(id);
                    const note    = document.getElementById('approve-competing');
                    document.getElementById('approve-id').value            = id;
                    document.getElementById('approve-label').textContent   = request.label;
                    document.getElementById('approve-summary').textContent = request.summary;
                    note.textContent = request.competing === 1
                        ? '1 other pending request overlaps this time. It will need to be rejected.'
                        : request.competing + ' other pending requests overlap this time. They will need to be rejected.';
                    note.hidden = request.competing === 0;
                    approveBox.showModal();
                }

                function openReject(id, text, errors) {
                    const request = describe(id);
                    document.getElementById('reject-id').value            = id;
                    document.getElementById('reject-label').textContent   = request.label;
                    document.getElementById('reject-summary').textContent = request.summary;
                    reason.value = text || '';
                    showReasonError((errors || {}).reason);
                    rejectBox.showModal();
                    reason.focus();
                }

                document.querySelectorAll('[data-approve]').forEach(function (button) {
                    button.addEventListener('click', function () { openApprove(button.dataset.approve); });
                });

                document.querySelectorAll('[data-reject]').forEach(function (button) {
                    button.addEventListener('click', function () { openReject(button.dataset.reject, '', {}); });
                });

                document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        button.closest('dialog').close();
                    });
                });

                reason.addEventListener('input', function () {
                    if (reason.value.trim() !== '') showReasonError('');
                });

                rejectForm.addEventListener('submit', function (e) {
                    if (reason.value.trim() === '') {
                        e.preventDefault();
                        showReasonError('Give a reason. The requester will see it.');
                        reason.focus();
                    }
                });

                document.querySelectorAll('[data-auto-submit]').forEach(function (select) {
                    select.addEventListener('change', function () {
                        select.form.requestSubmit();
                    });
                });

                const reopen = <?= js_value($form_state) ?>;
                if (reopen) {
                    openReject(reopen.values.reservation_id, reopen.values.reason, reopen.errors);
                }
            })();
        </script>

    </main>

</body>
</html>
