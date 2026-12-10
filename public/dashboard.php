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

    if (($_SESSION['role'] ?? '') === 'Admin') {
        header('Location: admin_dashboard.php');
        exit;
    }

    $sections = [
        'catalog' => 'Catalog & bookings',
        'history' => 'Request history',
    ];

    function get_string($key) {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    const STATUSES = ['Pending', 'Approved', 'Rejected', 'Cancelled'];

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

    function format_moment($value) {
        return (new DateTimeImmutable($value))->format('j M, H:i');
    }

    // Request history: every status by default, newest first; "status" narrows it to one.
    function history_url($q, $status, $page = 1) {
        $query = ['tab' => 'history'];
        if ($q !== '') {
            $query['q'] = $q;
        }
        if ($status !== '') {
            $query['status'] = $status;
        }
        if ($page > 1) {
            $query['page'] = $page;
        }
        return 'dashboard.php?' . http_build_query($query);
    }

    $tab = get_string('tab');
    if (!isset($sections[$tab])) {
        $tab = 'catalog';
    }

    $search     = mb_substr(trim(get_string('q')), 0, 100);
    $equipment  = [];
    $load_error = false;

    $status_filter = get_string('status');
    if (!in_array($status_filter, STATUSES, true)) {
        $status_filter = '';
    }
    $per_page = 10;
    $page     = max(1, (int)get_string('page'));
    $pages    = 1;
    $total    = 0;
    $requests = [];
    $counts   = [];

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT username, role, status, max_booking_hours, password_version FROM users WHERE user_id = ?');
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $me = $stmt->fetch();
        if (!$me || $me['status'] !== 'Active' || $me['role'] !== ($_SESSION['role'] ?? '')) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account has changed. Please sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($me);

        if ($tab === 'catalog') {
            $sql    = "SELECT equipment_id, name, asset_tag, category, status, location
                       FROM equipment WHERE status <> 'Decommissioned'";
            $params = [];
            if ($search !== '') {
                $sql   .= ' AND (name LIKE ? OR asset_tag LIKE ?)';
                $like   = '%' . addcslashes($search, '%_\\') . '%';
                $params = [$like, $like];
            }
            $stmt = $pdo->prepare($sql . ' ORDER BY name');
            $stmt->execute($params);
            $equipment = $stmt->fetchAll();
        } elseif ($tab === 'history') {
            $user_id = (int)$_SESSION['user_id'];

            $stmt = $pdo->prepare('SELECT status, COUNT(*) FROM reservations WHERE user_id = ? GROUP BY status');
            $stmt->execute([$user_id]);
            $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $where  = ['r.user_id = ?'];
            $params = [$user_id];
            if ($status_filter !== '') {
                $where[]  = 'r.status = ?';
                $params[] = $status_filter;
            }
            if ($search !== '') {
                $where[] = '(e.name LIKE ? OR e.asset_tag LIKE ?)';
                $like    = '%' . addcslashes($search, '%_\\') . '%';
                array_push($params, $like, $like);
            }
            $where_sql = 'WHERE ' . implode(' AND ', $where);
            $from_sql  = 'FROM reservations r JOIN equipment e ON e.equipment_id = r.equipment_id';

            $stmt = $pdo->prepare("SELECT COUNT(*) {$from_sql} {$where_sql}");
            $stmt->execute($params);
            $total = (int)$stmt->fetchColumn();

            $pages = max(1, (int)ceil($total / $per_page));
            $page  = min($page, $pages);

            // approved_clash only matters for Pending rows: once someone else's overlapping request is
            // approved, the admin can't approve this one any more.
            $stmt = $pdo->prepare(
                "SELECT r.reservation_id, r.start_time, r.end_time, r.purpose, r.status, r.rejection_reason,
                        r.created_at, r.reviewed_at, r.cancelled_at,
                        e.name AS equipment_name, e.asset_tag, e.status AS equipment_status,
                        rv.username AS reviewer,
                        EXISTS (SELECT 1 FROM reservations a
                                WHERE a.equipment_id = r.equipment_id AND a.status = 'Approved'
                                  AND a.reservation_id <> r.reservation_id
                                  AND a.start_time < r.end_time AND a.end_time > r.start_time) AS approved_clash
                 {$from_sql}
                 LEFT JOIN users rv ON rv.user_id = r.reviewed_by
                 {$where_sql}
                 ORDER BY r.reservation_id DESC LIMIT ? OFFSET ?"
            );
            $position = 1;
            foreach ($params as $value) {
                $stmt->bindValue($position++, $value);
            }
            $stmt->bindValue($position++, $per_page, PDO::PARAM_INT);
            $stmt->bindValue($position, ($page - 1) * $per_page, PDO::PARAM_INT);
            $stmt->execute();
            $requests = $stmt->fetchAll();
        }
    } catch (\PDOException $e) {
        error_log('Dashboard DB error: ' . $e->getMessage());
        $load_error = true;
        $me = ['username' => $_SESSION['username'] ?? '', 'role' => $_SESSION['role'] ?? '', 'max_booking_hours' => 0];
    }

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $flash      = $_SESSION[$tab === 'history' ? 'history_flash' : 'catalog_flash'] ?? null;
    $form_state = $tab === 'catalog' ? ($_SESSION['booking_form'] ?? null) : null;
    unset($_SESSION['catalog_flash'], $_SESSION['booking_form'], $_SESSION['history_flash']);

    // Work out, for each history row, what the table shows and what the cancel dialog needs.
    $rows        = [];
    $cancel_data = [];
    $now         = new DateTimeImmutable();
    foreach ($requests as $row) {
        $id       = (int)$row['reservation_id'];
        $start    = new DateTimeImmutable($row['start_time']);
        $end      = new DateTimeImmutable($row['end_time']);
        $upcoming = $start > $now;

        // Each note is [tone, text]; tones map to colours in the template.
        $notes = [];
        if ($row['status'] === 'Pending') {
            if (!$upcoming) {
                $notes[] = ['muted', 'Not reviewed before the start time'];
            } elseif ($row['approved_clash']) {
                $notes[] = ['danger', "Another booking was approved for this time, so this request can't be approved"];
            } elseif ($row['equipment_status'] !== 'Available') {
                $notes[] = ['warning', $row['equipment_status'] === 'Maintenance' ? 'Equipment is under maintenance' : 'Equipment has been decommissioned'];
            } else {
                $notes[] = ['muted', 'Waiting for admin review'];
            }
        } elseif ($row['status'] === 'Approved' || $row['status'] === 'Rejected') {
            if ($row['reviewed_at']) {
                $notes[] = ['muted', 'by ' . ($row['reviewer'] ?? 'unknown') . ' · ' . format_moment($row['reviewed_at'])];
            }
            if ($row['status'] === 'Approved' && $upcoming && $row['equipment_status'] !== 'Available') {
                $notes[] = ['warning', $row['equipment_status'] === 'Maintenance'
                    ? 'Equipment is now under maintenance. Check with the lab before you go.'
                    : 'Equipment has been decommissioned. Check with the lab before you go.'];
            }
        } elseif ($row['status'] === 'Cancelled') {
            $notes[] = ['muted', 'You cancelled it' . ($row['cancelled_at'] ? ' · ' . format_moment($row['cancelled_at']) : '')];
        }

        $can_cancel = $upcoming && ($row['status'] === 'Pending' || $row['status'] === 'Approved');
        if ($can_cancel) {
            $cancel_data[$id] = [
                'label'    => request_label($id),
                'summary'  => $row['equipment_name'] . ', ' . describe_range($start, $end),
                'approved' => $row['status'] === 'Approved',
            ];
        }

        $rows[] = $row + [
            'id'         => $id,
            'label'      => request_label($id),
            'range'      => describe_range($start, $end),
            'duration'   => describe_minutes(intdiv($end->getTimestamp() - $start->getTimestamp(), 60)),
            'created'    => format_moment($row['created_at']),
            'notes'      => $notes,
            'can_cancel' => $can_cancel,
        ];
    }

    $all_count  = array_sum($counts);
    $back_query = http_build_query(array_filter(['q' => $search, 'status' => $status_filter], 'strlen') + ($page > 1 ? ['page' => $page] : []));

    $request_colors = [
        'Pending'   => 'border-warning-800 bg-warning-950 text-warning-400',
        'Approved'  => 'border-success-800 bg-success-950 text-success-400',
        'Rejected'  => 'border-danger-800 bg-danger-950 text-danger-400',
        'Cancelled' => 'border-ink-700 bg-ink-800 text-ink-300',
    ];

    $note_colors = [
        'muted'   => 'text-ink-400',
        'warning' => 'text-warning-400',
        'danger'  => 'text-danger-400',
    ];

    $role_plural = ['Student' => 'Students', 'Researcher' => 'Researchers'][$me['role']] ?? 'You';
    $max_hours   = (int)$me['max_booking_hours'];
    $initial     = mb_strtoupper(mb_substr($me['username'], 0, 1));

    $status_colors = [
        'Available'   => 'text-success-400',
        'Maintenance' => 'text-warning-400',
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
    <title><?= $sections[$tab] ?> - Lab System</title>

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
        }

        /* FullCalendar (catalog tab) in the app's dark theme. Its own stylesheet is injected by its script. */
        #calendar-el {
            --fc-border-color: var(--color-ink-700);
            --fc-page-bg-color: var(--color-ink-850);
            --fc-neutral-bg-color: var(--color-ink-800);
            --fc-today-bg-color: transparent;
            --fc-now-indicator-color: var(--color-accent-400);
            --fc-highlight-color: rgb(98 181 209 / 0.15);
            --fc-small-font-size: 0.75rem;
            font-size: 0.75rem;
            color: var(--color-ink-300);
        }
        #calendar-el .fc-timegrid-slot { height: 1.375rem; }
        #calendar-el .fc-timegrid-slot-label-cushion { color: var(--color-ink-400); font-variant-numeric: tabular-nums; }
        #calendar-el .fc-col-header-cell-cushion { padding: 0.375rem 0.25rem; }
        #calendar-el .fc-timegrid-event { border-radius: 0.375rem; font-size: 11px; }
        #calendar-el .fc-timegrid-event .fc-event-main { padding: 2px 4px; }
        #calendar-el .fc-event-time { font-variant-numeric: tabular-nums; }
        #calendar-el .fc-event-title { font-weight: 600; }
        #calendar-el.cal-pickable .fc-timegrid-col { cursor: pointer; }
        #calendar-el .cal-booked {
            --fc-event-bg-color: var(--color-danger-950);
            --fc-event-border-color: var(--color-danger-800);
            --fc-event-text-color: var(--color-danger-300);
        }
        #calendar-el .cal-mine {
            --fc-event-bg-color: rgb(82 168 198 / 0.15);
            --fc-event-border-color: rgb(82 168 198 / 0.6);
            --fc-event-text-color: var(--color-accent-300);
        }
        /* Other people's requests don't block a new one, so clicks and drags pass through them. */
        #calendar-el .cal-requested {
            --fc-event-bg-color: var(--color-warning-950);
            --fc-event-border-color: var(--color-warning-800);
            --fc-event-text-color: var(--color-warning-400);
            pointer-events: none;
        }
        #calendar-el .cal-pick,
        #calendar-el .fc-event-mirror {
            --fc-event-bg-color: rgb(98 181 209 / 0.12);
            --fc-event-border-color: var(--color-accent-400);
            --fc-event-text-color: var(--color-accent-300);
            border-style: dashed;
            pointer-events: none;
        }
        #calendar-el .cal-past {
            --fc-bg-event-color: var(--color-ink-950);
            --fc-bg-event-opacity: 0.6;
        }
    </style>
</head>
<body class="min-h-screen bg-ink-950 text-ink-100 antialiased">

    <header class="border-b border-ink-700 bg-ink-850">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-8 gap-y-3 px-4 py-3 sm:px-6">
            <a href="dashboard.php" class="flex items-center gap-3 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-accent-500 text-ink-950" aria-hidden="true">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 3h6"/><path d="M10 3v6.2L4.8 18.6A1.6 1.6 0 0 0 6.2 21h11.6a1.6 1.6 0 0 0 1.4-2.4L14 9.2V3"/><path d="M7.5 15h9"/>
                    </svg>
                </span>
                <span class="text-lg font-bold tracking-tight text-white">Lab System</span>
            </a>

            <nav class="order-last -mx-1 flex w-full gap-1 overflow-x-auto px-1 sm:order-none sm:w-auto" aria-label="Sections">
                <?php foreach ($sections as $key => $label): ?>
                    <a href="dashboard.php?tab=<?= $key ?>"
                       class="shrink-0 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap transition
                              focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                              <?= $key === $tab ? 'bg-ink-800 text-accent-400' : 'text-ink-300 hover:bg-ink-800 hover:text-white' ?>"
                       <?= $key === $tab ? 'aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
            </nav>

            <div class="ml-auto flex items-center gap-3">
                <span class="grid size-8 shrink-0 place-items-center rounded-full border border-ink-700 bg-ink-800 text-sm font-semibold text-white" aria-hidden="true"><?= htmlspecialchars($initial) ?></span>
                <span class="hidden text-sm text-ink-300 md:inline">
                    Welcome, <span class="font-semibold text-white"><?= htmlspecialchars($me['username']) ?></span> (<?= htmlspecialchars($me['role']) ?>)
                </span>
                <a href="logout.php"
                   class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold whitespace-nowrap text-white transition
                          hover:border-ink-600 hover:bg-ink-800
                          focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Sign out</a>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 py-8 sm:px-6 sm:py-10">

        <?php if ($tab === 'catalog'): ?>

            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-white">Available equipment</h1>
                    <p class="mt-1 text-sm text-ink-300">
                        <?= $role_plural ?> can book up to <?= $max_hours ?> hours per booking. Requests go to the lab admin for approval.
                    </p>
                </div>

                <form method="GET" action="dashboard.php" role="search" class="relative w-full shrink-0 sm:w-64">
                    <input type="hidden" name="tab" value="catalog">
                    <svg class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>
                    </svg>
                    <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" maxlength="100"
                           placeholder="Search by name or tag" aria-label="Search equipment by name or asset tag"
                           class="block w-full rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-3 pl-10 text-sm text-white placeholder:text-ink-300 transition
                                  hover:border-ink-600
                                  focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                </form>
            </div>

            <?php if ($flash): ?>
                <p role="status"
                   class="mt-5 rounded-xl border px-4 py-3 text-sm
                          <?= $flash['type'] === 'success' ? 'border-success-800 bg-success-950 text-success-400' : 'border-danger-800 bg-danger-950 text-danger-400' ?>">
                    <?= htmlspecialchars($flash['text']) ?>
                </p>
            <?php endif; ?>

            <?php if ($load_error): ?>
                <p role="alert" class="mt-5 rounded-xl border border-danger-800 bg-danger-950 px-4 py-3 text-sm text-danger-400">
                    Couldn't load the equipment catalog. Please reload the page in a moment.
                </p>
            <?php endif; ?>

            <div class="mt-5 overflow-hidden rounded-xl border border-ink-700 bg-ink-850">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-left text-sm">
                        <thead class="bg-ink-800 text-ink-300">
                            <tr>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Equipment name</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Asset tag</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Category</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Status</th>
                                <th scope="col" class="px-4 py-3.5 text-right font-medium whitespace-nowrap">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$equipment && !$load_error): ?>
                                <tr class="border-t border-ink-700">
                                    <td colspan="5" class="px-4 py-10 text-center text-ink-300">
                                        <?php if ($search !== ''): ?>
                                            No equipment matches “<?= htmlspecialchars($search) ?>”.
                                            <a href="dashboard.php?tab=catalog"
                                               class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear search</a>
                                        <?php else: ?>
                                            No equipment in the catalog yet.
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($equipment as $item): ?>
                                <tr class="border-t border-ink-700 transition-colors hover:bg-ink-800/40">
                                    <td class="px-4 py-4 font-semibold text-white"><?= htmlspecialchars($item['name']) ?></td>
                                    <td class="px-4 py-4 text-ink-400"><?= htmlspecialchars($item['asset_tag']) ?></td>
                                    <td class="px-4 py-4"><?= htmlspecialchars($item['category']) ?></td>
                                    <td class="px-4 py-4">
                                        <span class="inline-flex items-center gap-2 font-medium <?= $status_colors[$item['status']] ?? 'text-ink-300' ?>">
                                            <span class="size-2 rounded-full bg-current" aria-hidden="true"></span>
                                            <?= htmlspecialchars($item['status']) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-4 text-right">
                                        <?php if ($item['status'] === 'Available'): ?>
                                            <button type="button" data-calendar="<?= (int)$item['equipment_id'] ?>"
                                                    aria-label="Request booking for <?= htmlspecialchars($item['name']) ?>"
                                                    class="cursor-pointer rounded-md bg-accent-500 px-3 py-1.5 text-xs font-semibold whitespace-nowrap text-ink-950 transition
                                                           hover:bg-accent-400
                                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Request booking</button>
                                        <?php else: ?>
                                            <button type="button" data-calendar="<?= (int)$item['equipment_id'] ?>"
                                                    aria-label="View the schedule for <?= htmlspecialchars($item['name']) ?>"
                                                    class="cursor-pointer rounded-md border border-ink-700 bg-ink-900 px-3 py-1.5 text-xs font-semibold whitespace-nowrap text-white transition
                                                           hover:border-ink-600 hover:bg-ink-800
                                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">View schedule</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <dialog id="booking-dialog" aria-labelledby="booking-title"
                    class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-[34rem] rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                           backdrop:bg-ink-950/70 backdrop:backdrop-blur-sm">
                <form id="booking-form" action="process_booking.php" method="POST" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="equipment_id" id="booking-equipment-id" value="">
                    <input type="hidden" name="back_q" value="<?= htmlspecialchars($search) ?>">

                    <div class="flex items-start justify-between gap-4 border-b border-ink-700 px-5 pt-5 pb-4 sm:px-6">
                        <div class="min-w-0">
                            <h2 id="booking-title" class="text-lg font-bold tracking-tight text-white">Request booking</h2>
                            <p id="booking-subtitle" class="mt-0.5 text-sm text-ink-300"></p>
                        </div>
                        <button type="button" data-close-dialog aria-label="Close"
                                class="-mt-1 -mr-2 grid size-8 shrink-0 cursor-pointer place-items-center rounded-lg text-ink-300 transition
                                       hover:bg-ink-800 hover:text-white
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true">
                                <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                            </svg>
                        </button>
                    </div>

                    <div class="space-y-4 px-5 py-5 sm:px-6">
                        <p id="booking-alert" role="alert" hidden
                           class="rounded-lg border border-danger-800 bg-danger-950 px-3 py-2.5 text-sm text-danger-400"></p>

                        <!-- Times are picked on the calendar only; they're shown here and sent as hidden fields. -->
                        <input type="hidden" name="start_time" id="booking-start" value="">
                        <input type="hidden" name="end_time" id="booking-end" value="">

                        <div role="group" aria-labelledby="booking-time-label">
                            <div class="mb-2 flex items-baseline justify-between gap-3">
                                <p id="booking-time-label" class="text-sm font-semibold text-white">Time</p>
                                <span class="text-xs text-ink-300">Max allowed: <?= $max_hours ?> hours</span>
                            </div>
                            <div id="booking-time-card"
                                 class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border border-ink-700 bg-ink-800 px-3 py-2.5">
                                <div class="min-w-0">
                                    <p id="booking-when" class="text-sm font-semibold text-white"></p>
                                    <p id="booking-times" class="text-sm text-ink-300 tabular-nums"></p>
                                </div>
                                <button type="button" id="booking-change-time" aria-describedby="booking-time-error"
                                        class="cursor-pointer rounded-md border border-ink-700 bg-ink-900 px-3 py-1.5 text-xs font-semibold whitespace-nowrap text-white transition
                                               hover:border-ink-600 hover:bg-ink-850
                                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Change time</button>
                            </div>
                            <p id="booking-time-error" class="mt-1.5 text-xs text-danger-400" hidden></p>
                            <p id="booking-availability" class="mt-2 text-xs" aria-live="polite" hidden></p>
                        </div>

                        <div>
                            <label for="booking-purpose" class="mb-2 block text-sm font-semibold text-white">Research purpose</label>
                            <textarea id="booking-purpose" name="purpose" rows="3" maxlength="200"
                                      placeholder="Absorbance testing for CHE301 project" aria-describedby="booking-purpose-error booking-count"
                                      class="block w-full resize-y rounded-lg border border-ink-700 bg-ink-800 px-3 py-2.5 text-sm text-white placeholder:text-ink-400 transition
                                             hover:border-ink-600
                                             focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                             aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"></textarea>
                            <div class="mt-1.5 flex items-start justify-between gap-3">
                                <p id="booking-purpose-error" class="text-xs text-danger-400" hidden></p>
                                <span id="booking-count" class="ml-auto text-xs text-ink-400">0 / 200</span>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap justify-end gap-3 border-t border-ink-700 px-5 py-4 sm:px-6">
                        <button type="button" data-close-dialog
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2.5 text-sm font-semibold whitespace-nowrap text-white transition
                                       hover:border-ink-600 hover:bg-ink-800
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                        <button type="submit"
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-4 py-2.5 text-sm font-semibold whitespace-nowrap text-ink-950 transition
                                       hover:bg-accent-400
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Confirm reservation</button>
                    </div>
                </form>
            </dialog>

            <dialog id="calendar-dialog" aria-labelledby="calendar-title" aria-describedby="calendar-subtitle"
                    class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-5xl rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                           backdrop:bg-ink-950/70 backdrop:backdrop-blur-sm">
                <div class="flex items-start justify-between gap-4 border-b border-ink-700 px-5 pt-5 pb-4 sm:px-6">
                    <div class="min-w-0">
                        <h2 id="calendar-title" class="text-lg font-bold tracking-tight text-white">Choose a time</h2>
                        <p id="calendar-subtitle" class="mt-0.5 text-sm text-ink-300"></p>
                    </div>
                    <button type="button" data-close-dialog aria-label="Close"
                            class="-mt-1 -mr-2 grid size-8 shrink-0 cursor-pointer place-items-center rounded-lg text-ink-300 transition
                                   hover:bg-ink-800 hover:text-white
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true">
                            <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                        </svg>
                    </button>
                </div>

                <div class="space-y-4 px-5 py-4 sm:px-6">
                    <p id="calendar-maintenance" hidden
                       class="rounded-lg border border-warning-800 bg-warning-950 px-3 py-2.5 text-sm text-warning-400">
                        This equipment is under maintenance and can't be booked right now. Bookings already made are still shown.
                    </p>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <button type="button" id="calendar-prev" aria-label="Previous 7 days"
                                    class="grid size-8 cursor-pointer place-items-center rounded-lg border border-ink-700 bg-ink-900 text-white transition
                                           hover:border-ink-600 hover:bg-ink-800
                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                                           disabled:cursor-not-allowed disabled:opacity-40">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                            </button>
                            <button type="button" id="calendar-today"
                                    class="cursor-pointer rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-xs font-semibold text-white transition
                                           hover:border-ink-600 hover:bg-ink-800
                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                                           disabled:cursor-not-allowed disabled:opacity-40">Today</button>
                            <button type="button" id="calendar-next" aria-label="Next 7 days"
                                    class="grid size-8 cursor-pointer place-items-center rounded-lg border border-ink-700 bg-ink-900 text-white transition
                                           hover:border-ink-600 hover:bg-ink-800
                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                            </button>
                            <h3 id="calendar-range" aria-live="polite" class="ml-1 text-sm font-semibold text-white"></h3>
                        </div>
                        <p id="calendar-status" class="text-xs text-ink-400" aria-live="polite"></p>
                    </div>

                    <p id="calendar-error" role="alert" hidden
                       class="rounded-lg border border-danger-800 bg-danger-950 px-3 py-2.5 text-sm text-danger-400">
                        The calendar couldn't load. Check your internet connection and reload the page.
                    </p>

                    <!-- FullCalendar renders here (time grid, 7 days on wide screens, 3 on narrow ones). -->
                    <div id="calendar-el" class="transition-opacity select-none"></div>

                    <ul class="flex flex-wrap gap-x-5 gap-y-2 text-xs text-ink-300" aria-hidden="true">
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-ink-700 bg-ink-850"></span>Free</li>
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-accent-500/60 bg-accent-500/15"></span>Yours</li>
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-warning-800 bg-warning-950"></span>Requested by someone else</li>
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-danger-800 bg-danger-950"></span>Booked</li>
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-ink-700 bg-ink-950/60"></span>Past</li>
                        <li class="flex items-center gap-2"><span class="h-3 w-5 rounded-sm border border-dashed border-accent-400 bg-accent-400/10"></span>Your current pick</li>
                    </ul>

                    <div>
                        <h3 id="calendar-list-title" class="text-sm font-semibold text-white">Booked and requested times</h3>
                        <ul id="calendar-list" class="mt-1 divide-y divide-ink-700 text-sm" aria-labelledby="calendar-list-title"></ul>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-ink-700 px-5 py-4 sm:px-6">
                    <p id="calendar-hint" class="text-xs text-ink-400" aria-live="polite">
                        Drag across the time you need, or click a start time for 1 hour. <?= $role_plural ?> can book up to <?= $max_hours ?> hours at a time.
                    </p>
                    <button type="button" data-close-dialog
                            class="ml-auto inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2.5 text-sm font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Close</button>
                </div>
            </dialog>

            <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.22/index.global.min.js"
                    integrity="sha256-Zfkn8YAss1QoucXiqNInZjOIConuXqX5p3J/eYknhuo=" crossorigin="anonymous"></script>
            <script>
                (function () {
                    const EQUIPMENT   = <?= js_value((object)array_column($equipment, null, 'equipment_id')) ?>;
                    const MAX_MINUTES = <?= $max_hours * 60 ?>;
                    const ROLE_PLURAL = <?= js_value($role_plural) ?>;
                    const MAX_HOURS   = <?= $max_hours ?>;

                    const DAY_NAMES       = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                    const MONTH_NAMES     = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                    const SNAP            = 15;                        // minutes a click or drag snaps to
                    const DEFAULT_MINUTES = Math.min(60, MAX_MINUTES); // length of a request started with a click
                    const REFRESH_MS      = 60000;

                    // ---- Dates ----

                    function pad(n) {
                        return String(n).padStart(2, '0');
                    }
                    function toDateValue(date) {
                        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
                    }
                    function toInputValue(date) {
                        return toDateValue(date) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
                    }
                    function parseInput(value) {
                        if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(value)) return null;
                        const date = new Date(value);
                        return isNaN(date) ? null : date;
                    }
                    function startOfDay(date) {
                        return new Date(date.getFullYear(), date.getMonth(), date.getDate());
                    }
                    function addDays(date, days) {
                        return new Date(date.getFullYear(), date.getMonth(), date.getDate() + days);
                    }
                    function clock(date) {
                        return pad(date.getHours()) + ':' + pad(date.getMinutes());
                    }
                    function shortDay(date) {
                        return DAY_NAMES[date.getDay()] + ' ' + date.getDate() + ' ' + MONTH_NAMES[date.getMonth()];
                    }
                    function minutesBetween(a, b) {
                        return Math.round((b - a) / 60000);
                    }
                    function describeMinutes(minutes) {
                        const hours = Math.floor(minutes / 60);
                        const rest  = minutes % 60;
                        const parts = [];
                        if (hours > 0) parts.push(hours + (hours === 1 ? ' hr' : ' hrs'));
                        if (rest > 0) parts.push(rest + ' min');
                        return parts.join(' ');
                    }
                    // "11:00–12:00", or with the days when it runs past midnight.
                    function describeSpan(a, b) {
                        return toDateValue(a) === toDateValue(b)
                            ? clock(a) + '–' + clock(b)
                            : shortDay(a) + ' ' + clock(a) + ' – ' + shortDay(b) + ' ' + clock(b);
                    }
                    function describeBooking(b) {
                        return toDateValue(b.start) === toDateValue(b.end)
                            ? shortDay(b.start) + ' · ' + describeSpan(b.start, b.end)
                            : describeSpan(b.start, b.end);
                    }
                    // "6–12 Dec 2026", "28 Dec 2026 – 3 Jan 2027"
                    function spanLabel(first, last) {
                        const month = function (d) { return MONTH_NAMES[d.getMonth()]; };
                        if (first.getFullYear() !== last.getFullYear()) {
                            return first.getDate() + ' ' + month(first) + ' ' + first.getFullYear() + ' – ' + last.getDate() + ' ' + month(last) + ' ' + last.getFullYear();
                        }
                        if (first.getMonth() !== last.getMonth()) {
                            return first.getDate() + ' ' + month(first) + ' – ' + last.getDate() + ' ' + month(last) + ' ' + last.getFullYear();
                        }
                        return first.getDate() + '–' + last.getDate() + ' ' + month(last) + ' ' + last.getFullYear();
                    }

                    function make(tag, className, text) {
                        const node = document.createElement(tag);
                        if (className) node.className = className;
                        if (text !== undefined) node.textContent = text;
                        return node;
                    }

                    // ---- Booking dialog: times come from the calendar and are only shown here ----

                    const dialog       = document.getElementById('booking-dialog');
                    const form         = document.getElementById('booking-form');
                    const equipmentId  = document.getElementById('booking-equipment-id');
                    const subtitle     = document.getElementById('booking-subtitle');
                    const alertBox     = document.getElementById('booking-alert');
                    const start        = document.getElementById('booking-start');
                    const end          = document.getElementById('booking-end');
                    const timeCard     = document.getElementById('booking-time-card');
                    const whenText     = document.getElementById('booking-when');
                    const timesText    = document.getElementById('booking-times');
                    const timeError    = document.getElementById('booking-time-error');
                    const changeTime   = document.getElementById('booking-change-time');
                    const availability = document.getElementById('booking-availability');
                    const purpose      = document.getElementById('booking-purpose');
                    const purposeError = document.getElementById('booking-purpose-error');
                    const count        = document.getElementById('booking-count');

                    function pickedRange() {
                        const from = parseInput(start.value);
                        const to   = parseInput(end.value);
                        return from && to && to > from ? { start: from, end: to } : null;
                    }

                    function showTimes() {
                        const range = pickedRange();
                        if (!range) {
                            whenText.textContent  = 'No time picked yet';
                            timesText.textContent = 'Choose one on the calendar.';
                            return;
                        }
                        whenText.textContent  = shortDay(range.start) + ' ' + range.start.getFullYear();
                        timesText.textContent = describeSpan(range.start, range.end) + ' · ' + describeMinutes(minutesBetween(range.start, range.end));
                    }

                    function showErrors(errors) {
                        const timeMessage = errors.start_time || errors.end_time || '';
                        timeError.textContent = timeMessage;
                        timeError.hidden = !timeMessage;
                        timeCard.classList.toggle('border-danger-400', !!timeMessage);
                        timeCard.classList.toggle('border-ink-700', !timeMessage);

                        purposeError.textContent = errors.purpose || '';
                        purposeError.hidden = !errors.purpose;
                        if (errors.purpose) purpose.setAttribute('aria-invalid', 'true');
                        else purpose.removeAttribute('aria-invalid');

                        alertBox.textContent = errors.form || '';
                        alertBox.hidden = !errors.form;
                    }

                    let latestCheck = 0;

                    function showAvailability(tone, message) {
                        availability.classList.remove('text-success-400', 'text-warning-400', 'text-danger-400');
                        availability.classList.add(tone === 'free' ? 'text-success-400' : tone === 'competing' ? 'text-warning-400' : 'text-danger-400');
                        availability.textContent = message;
                        availability.hidden = false;
                    }

                    // The calendar only lets free times be picked, but bookings can change while the form is open.
                    function checkAvailability() {
                        const range = pickedRange();
                        if (!range || !equipmentId.value) {
                            availability.hidden = true;
                            return;
                        }

                        const query = new URLSearchParams({
                            equipment_id: equipmentId.value,
                            from: toDateValue(range.start),
                            to: toDateValue(addDays(range.end, 1)),
                        });
                        const thisCheck = ++latestCheck;

                        fetch('availability.php?' + query, { headers: { Accept: 'application/json' } })
                            .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
                            .then(function (data) {
                                if (thisCheck !== latestCheck) return;

                                const overlapping = data.bookings
                                    .map(function (b) { return { start: new Date(b.start), end: new Date(b.end), status: b.status, mine: b.mine }; })
                                    .filter(function (b) { return b.start < range.end && b.end > range.start; });
                                const approved  = overlapping.find(function (b) { return !b.mine && b.status === 'Approved'; });
                                const mine      = overlapping.find(function (b) { return b.mine; });
                                const competing = overlapping.find(function (b) { return !b.mine && b.status === 'Pending'; });

                                if (approved) {
                                    showAvailability('clash', 'Clashes with an approved booking (' + describeSpan(approved.start, approved.end) + '). Change the time.');
                                } else if (mine) {
                                    showAvailability('clash', 'You already have a request at this time (' + describeSpan(mine.start, mine.end) + ').');
                                } else if (competing) {
                                    showAvailability('competing', 'Someone else has requested ' + describeSpan(competing.start, competing.end) + '. The admin will choose between requests.');
                                } else {
                                    showAvailability('free', 'This time is free.');
                                }
                            })
                            .catch(function () {
                                if (thisCheck === latestCheck) availability.hidden = true;
                            });
                    }

                    function openBooking(id, values, errors) {
                        const item = EQUIPMENT[id];

                        form.reset();
                        equipmentId.value = id;
                        subtitle.textContent = item
                            ? item.name + ' (' + item.asset_tag + ') · ' + item.location
                            : 'Equipment #' + id;

                        start.value   = values.start_time || '';
                        end.value     = values.end_time || '';
                        purpose.value = values.purpose || '';
                        count.textContent = purpose.value.length + ' / 200';

                        showTimes();
                        showErrors(errors || {});
                        checkAvailability();
                        dialog.showModal();

                        // A form-wide error from the server (a clash, an overlapping request of your own) is
                        // fixed by changing the time, unless the purpose needs fixing too.
                        const errs = errors || {};
                        if (errs.start_time || errs.end_time || (errs.form && !errs.purpose)) changeTime.focus();
                        else purpose.focus();
                    }

                    purpose.addEventListener('input', function () {
                        purpose.removeAttribute('aria-invalid');
                        count.textContent = purpose.value.length + ' / 200';
                    });

                    form.addEventListener('submit', function (e) {
                        const range  = pickedRange();
                        const errors = {};

                        if (!range) {
                            errors.start_time = 'Pick a time on the calendar.';
                        } else if (range.start <= new Date()) {
                            errors.start_time = 'That start time has passed. Pick a new time.';
                        } else if (minutesBetween(range.start, range.end) > MAX_MINUTES) {
                            errors.end_time = 'That is ' + describeMinutes(minutesBetween(range.start, range.end)) + '. '
                                + ROLE_PLURAL + ' can book up to ' + MAX_HOURS + ' hours at a time.';
                        }

                        if (purpose.value.trim() === '') {
                            errors.purpose = 'Describe what you will use the equipment for.';
                        }

                        if (Object.keys(errors).length > 0) {
                            e.preventDefault();
                            showErrors(errors);
                            (errors.start_time || errors.end_time ? changeTime : purpose).focus();
                        }
                    });

                    changeTime.addEventListener('click', function () {
                        const range = pickedRange();
                        dialog.close();
                        openCalendar(equipmentId.value, range ? range.start : new Date(), range);
                    });

                    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            button.closest('dialog').close();
                        });
                    });

                    // ---- Availability calendar (FullCalendar), fed by availability.php and refreshed while open ----

                    const calendarDialog      = document.getElementById('calendar-dialog');
                    const calendarEl          = document.getElementById('calendar-el');
                    const calendarTitle       = document.getElementById('calendar-title');
                    const calendarSubtitle    = document.getElementById('calendar-subtitle');
                    const calendarMaintenance = document.getElementById('calendar-maintenance');
                    const calendarError       = document.getElementById('calendar-error');
                    const calendarRange       = document.getElementById('calendar-range');
                    const calendarStatus      = document.getElementById('calendar-status');
                    const calendarPrev        = document.getElementById('calendar-prev');
                    const calendarToday       = document.getElementById('calendar-today');
                    const calendarNext        = document.getElementById('calendar-next');
                    const calendarList        = document.getElementById('calendar-list');
                    const calendarHint        = document.getElementById('calendar-hint');
                    const BOOKABLE_HINT       = calendarHint.textContent.trim();
                    const MAINTENANCE_HINT    = 'Requests open again once the equipment is back from maintenance.';

                    const cal = {
                        api: null,          // the FullCalendar instance, created on first open
                        id: null,
                        bookable: false,
                        ready: false,       // bookings for the range on screen have loaded
                        rangeKey: '',       // equipment + range the cached bookings belong to
                        cache: [],
                        request: 0,
                        timer: null,
                    };

                    // What a booking is to this user. Other people's pending requests don't block a new
                    // request (the admin picks one); approved bookings and the user's own do.
                    function bookingKind(b) {
                        if (b.mine) {
                            return { label: b.status === 'Approved' ? 'Your booking' : 'Your request', blocking: true, className: 'cal-mine',
                                     badge: 'border-accent-500/60 bg-accent-500/15 text-accent-300' };
                        }
                        if (b.status === 'Approved') {
                            return { label: 'Booked', blocking: true, className: 'cal-booked', badge: 'border-danger-800 bg-danger-950 text-danger-300' };
                        }
                        return { label: 'Requested', blocking: false, className: 'cal-requested', badge: 'border-warning-800 bg-warning-950 text-warning-400' };
                    }

                    function canPick() {
                        return cal.bookable && cal.ready;
                    }

                    function setStatus(message, isError) {
                        calendarStatus.textContent = message;
                        calendarStatus.classList.toggle('text-danger-400', isError);
                        calendarStatus.classList.toggle('text-ink-400', !isError);
                    }

                    function restoreHint() {
                        calendarHint.textContent = cal.bookable ? BOOKABLE_HINT : MAINTENANCE_HINT;
                    }

                    function toEvent(b) {
                        const kind = bookingKind(b);
                        return {
                            start: b.start,
                            end: b.end,
                            title: kind.label,
                            classNames: [kind.className],
                            extendedProps: {
                                blocking: kind.blocking,
                                booking: { start: new Date(b.start), end: new Date(b.end), status: b.status, mine: b.mine },
                            },
                        };
                    }

                    // Today's time that has gone, shaded and not pickable.
                    function pastEvent() {
                        const now = new Date();
                        return { start: startOfDay(now), end: now, display: 'background', classNames: ['cal-past'],
                                 extendedProps: { blocking: true, past: true } };
                    }

                    function fetchBookings(info, success) {
                        const from        = toDateValue(info.start);
                        const to          = toDateValue(info.end);
                        const key         = cal.id + '|' + from + '|' + to;
                        const thisRequest = ++cal.request;

                        if (key !== cal.rangeKey) {
                            cal.ready = false;
                            calendarEl.classList.add('opacity-60');
                            calendarEl.classList.remove('cal-pickable');
                            setStatus('Loading…', false);
                        }

                        const query = new URLSearchParams({ equipment_id: cal.id, from: from, to: to });
                        fetch('availability.php?' + query, { headers: { Accept: 'application/json' } })
                            .then(function (response) {
                                return response.json()
                                    .catch(function () { return {}; })
                                    .then(function (data) {
                                        if (!response.ok || !Array.isArray(data.bookings)) {
                                            return Promise.reject({ message: data.error });
                                        }
                                        return data;
                                    });
                            })
                            .then(function (data) {
                                const events = data.bookings.map(toEvent);
                                if (thisRequest === cal.request) {
                                    cal.rangeKey = key;
                                    cal.cache    = events;
                                    cal.ready    = true;
                                    calendarEl.classList.remove('opacity-60');
                                    calendarEl.classList.toggle('cal-pickable', canPick());
                                    setStatus('Live · updated ' + clock(new Date()), false);
                                }
                                success(events.concat(pastEvent()));
                            })
                            .catch(function (error) {
                                // Keep showing what we had for this range if a refresh fails.
                                const keep = key === cal.rangeKey;
                                if (thisRequest === cal.request) {
                                    if (!keep) cal.ready = false;
                                    calendarEl.classList.remove('opacity-60');
                                    calendarEl.classList.toggle('cal-pickable', canPick());
                                    // A server message comes as a plain object; a network failure is an Error
                                    // whose text ("Failed to fetch") means nothing to the user.
                                    const message = error instanceof Error ? '' : error.message;
                                    setStatus(message || "Couldn't load bookings. Check your connection and try again.", true);
                                }
                                success((keep ? cal.cache : []).concat(pastEvent()));
                            });
                    }

                    function blockingSpans() {
                        return cal.api.getEvents()
                            .filter(function (e) { return e.extendedProps.blocking && !e.extendedProps.past; })
                            .map(function (e) { return { start: e.start, end: e.end || e.start }; });
                    }

                    // A click asks for DEFAULT_MINUTES from the clicked time: moved past the current time and
                    // past anything that blocks it, and cut short at the next blocking booking.
                    function slotFrom(date) {
                        const now = new Date();
                        if (date.getTime() + SNAP * 60000 <= now.getTime()) {
                            return { reason: 'That time has passed. Pick a later one.' };
                        }

                        let from = date;
                        if (from < now) {
                            from = new Date(now);
                            from.setSeconds(0, 0);
                            from.setMinutes((Math.floor(from.getMinutes() / SNAP) + 1) * SNAP);
                        }

                        const spans = blockingSpans();
                        let moved = true;
                        while (moved) {
                            moved = false;
                            spans.forEach(function (s) {
                                if (s.start <= from && s.end > from) {
                                    from  = s.end;
                                    moved = true;
                                }
                            });
                        }
                        if (toDateValue(from) !== toDateValue(date)) {
                            return { reason: 'There is no free time left that day after this point.' };
                        }

                        let to = new Date(from.getTime() + DEFAULT_MINUTES * 60000);
                        spans.forEach(function (s) {
                            if (s.start > from && s.start < to) to = s.start;
                        });
                        return { range: { start: from, end: to } };
                    }

                    // Checked by FullCalendar while dragging; the hint says why a selection isn't allowed.
                    function allowSelection(info) {
                        if (!canPick() || info.allDay) return false;

                        const minutes = minutesBetween(info.start, info.end);
                        if (info.start < new Date()) {
                            calendarHint.textContent = 'That time has passed. Pick a later one.';
                            return false;
                        }
                        const clash = blockingSpans().find(function (s) { return s.start < info.end && s.end > info.start; });
                        if (clash) {
                            calendarHint.textContent = "That overlaps a time that's already taken (" + describeSpan(clash.start, clash.end) + ').';
                            return false;
                        }
                        if (minutes > MAX_MINUTES) {
                            calendarHint.textContent = 'That is ' + describeMinutes(minutes) + '. ' + ROLE_PLURAL + ' can book up to ' + MAX_HOURS + ' hours at a time.';
                            return false;
                        }
                        calendarHint.textContent = describeSpan(info.start, info.end) + ' · ' + describeMinutes(minutes);
                        return true;
                    }

                    function pickRange(range) {
                        // Carry over a purpose the user already typed for this equipment.
                        const keep = equipmentId.value === String(cal.id) ? purpose.value : '';
                        calendarDialog.close();
                        openBooking(cal.id, { start_time: toInputValue(range.start), end_time: toInputValue(range.end), purpose: keep }, {});
                    }

                    function renderList() {
                        calendarList.replaceChildren();
                        if (!cal.api || !cal.ready) return;

                        const view  = cal.api.view;
                        const items = cal.api.getEvents()
                            .filter(function (e) { return e.extendedProps.booking && e.start < view.activeEnd && (e.end || e.start) > view.activeStart; })
                            .map(function (e) { return e.extendedProps.booking; })
                            .sort(function (a, b) { return a.start - b.start || a.end - b.end; });

                        if (items.length === 0) {
                            const days = Math.round((view.activeEnd - view.activeStart) / 86400000);
                            calendarList.appendChild(make('li', 'py-2 text-ink-400', 'Nothing booked or requested in these ' + days + ' days.'));
                            return;
                        }
                        items.forEach(function (b) {
                            const kind = bookingKind(b);
                            const item = make('li', 'flex items-center justify-between gap-3 py-2');
                            item.appendChild(make('span', 'text-ink-100', describeBooking(b)));
                            item.appendChild(make('span', 'shrink-0 rounded-full border px-2 py-0.5 text-xs font-semibold whitespace-nowrap ' + kind.badge, kind.label));
                            calendarList.appendChild(item);
                        });
                    }

                    function onDatesSet(info) {
                        const days    = Math.round((info.end - info.start) / 86400000);
                        const atStart = info.start <= startOfDay(new Date());

                        calendarRange.textContent = spanLabel(info.start, addDays(info.end, -1));
                        calendarPrev.disabled  = atStart;
                        calendarToday.disabled = atStart;
                        calendarPrev.setAttribute('aria-label', 'Previous ' + days + ' days');
                        calendarNext.setAttribute('aria-label', 'Next ' + days + ' days');
                        if (atStart && (document.activeElement === calendarPrev || document.activeElement === calendarToday)) {
                            calendarNext.focus();
                        }
                    }

                    function narrowView() {
                        return window.innerWidth < 640 ? 'days3' : 'days7';
                    }

                    function calendarHeight() {
                        return Math.round(Math.max(320, Math.min(560, window.innerHeight - 340)));
                    }

                    function createCalendar() {
                        cal.api = new FullCalendar.Calendar(calendarEl, {
                            initialView: narrowView(),
                            views: {
                                days7: { type: 'timeGrid', duration: { days: 7 } },
                                days3: { type: 'timeGrid', duration: { days: 3 } },
                            },
                            headerToolbar: false,
                            height: calendarHeight(),
                            validRange: function (nowDate) { return { start: startOfDay(nowDate) }; },
                            allDaySlot: false,
                            nowIndicator: true,
                            slotDuration: '00:30:00',
                            snapDuration: { minutes: SNAP },
                            scrollTime: '08:00:00',
                            scrollTimeReset: false,
                            slotEventOverlap: false,
                            slotLabelFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
                            eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
                            dayHeaderContent: function (arg) {
                                const cell = make('div', 'text-center leading-tight');
                                cell.appendChild(make('div', 'text-[11px] font-semibold tracking-wide uppercase ' + (arg.isToday ? 'text-accent-400' : 'text-ink-400'),
                                                      arg.isToday ? 'Today' : DAY_NAMES[arg.date.getDay()]));
                                cell.appendChild(make('div', 'text-sm font-semibold ' + (arg.isToday ? 'text-accent-300' : 'text-white'),
                                                      arg.date.getDate() + ' ' + MONTH_NAMES[arg.date.getMonth()]));
                                return { domNodes: [cell] };
                            },
                            selectable: true,
                            selectMirror: true,
                            selectMinDistance: 5,       // a click (no drag) is a dateClick instead
                            selectLongPressDelay: 300,  // touch: press and hold, then drag
                            // Overlaps are checked in allowSelection (not selectOverlap, which FullCalendar
                            // checks first and silently), so the hint can say why a drag isn't allowed.
                            selectAllow: allowSelection,
                            select: function (info) {
                                cal.api.unselect();
                                if (canPick()) pickRange({ start: info.start, end: info.end });
                            },
                            unselect: restoreHint,
                            dateClick: function (info) {
                                if (!canPick() || info.allDay) return;
                                const slot = slotFrom(info.date);
                                if (slot.range) pickRange(slot.range);
                                else calendarHint.textContent = slot.reason;
                            },
                            events: fetchBookings,
                            eventsSet: renderList,
                            eventDidMount: function (info) {
                                const b = info.event.extendedProps.booking;
                                if (b) info.el.title = info.event.title + ' · ' + describeBooking(b);
                            },
                            datesSet: onDatesSet,
                            windowResize: function () {
                                cal.api.setOption('height', calendarHeight());
                                if (cal.api.view.type !== narrowView()) cal.api.changeView(narrowView());
                            },
                        });
                        cal.api.render();
                    }

                    // `around` picks which days to show; `pick` is the time already chosen, shown dashed.
                    function openCalendar(id, around, pick) {
                        const item = EQUIPMENT[id];

                        cal.id       = String(id);
                        cal.bookable = !!item && item.status === 'Available';
                        cal.ready    = false;
                        cal.rangeKey = '';
                        cal.cache    = [];

                        calendarTitle.textContent = cal.bookable ? 'Choose a time' : 'Schedule';
                        calendarSubtitle.textContent = item
                            ? item.name + ' (' + item.asset_tag + ') · ' + item.location
                            : 'Equipment #' + id;
                        calendarMaintenance.hidden = cal.bookable;
                        calendarList.replaceChildren();
                        restoreHint();
                        setStatus('', false);

                        calendarDialog.showModal();

                        if (!window.FullCalendar) {
                            calendarError.hidden = false;
                            [calendarPrev, calendarToday, calendarNext].forEach(function (b) { b.disabled = true; });
                            return;
                        }

                        // Created while the dialog is open, so it can measure itself.
                        if (!cal.api) createCalendar();
                        else cal.api.setOption('height', calendarHeight());

                        cal.api.setOption('selectable', cal.bookable);
                        cal.api.removeAllEvents();
                        if (pick) {
                            cal.api.addEvent({ start: pick.start, end: pick.end, title: 'Current pick', classNames: ['cal-pick'],
                                               extendedProps: { blocking: false } });
                        }

                        // Show the 7 (or 3) days that hold `around`, counting from today.
                        const today = startOfDay(new Date());
                        const days  = cal.api.view.type === 'days3' ? 3 : 7;
                        const diff  = Math.max(0, Math.round((startOfDay(around) - today) / 86400000));
                        cal.api.gotoDate(addDays(today, Math.floor(diff / days) * days));
                        cal.api.refetchEvents();
                        cal.api.updateSize();
                        cal.api.scrollToTime(pick ? pad(Math.max(0, pick.start.getHours() - 1)) + ':00:00' : '08:00:00');

                        clearInterval(cal.timer);
                        cal.timer = setInterval(function () {
                            if (!document.hidden) cal.api.refetchEvents();
                        }, REFRESH_MS);
                    }

                    calendarPrev.addEventListener('click', function () {
                        if (!cal.api) return;
                        const view = cal.api.view;
                        const days = Math.round((view.activeEnd - view.activeStart) / 86400000);
                        // Never step to a range that starts before today.
                        if (addDays(view.activeStart, -days) < startOfDay(new Date())) cal.api.today();
                        else cal.api.prev();
                    });
                    calendarToday.addEventListener('click', function () {
                        if (cal.api) cal.api.today();
                    });
                    calendarNext.addEventListener('click', function () {
                        if (cal.api) cal.api.next();
                    });

                    calendarDialog.addEventListener('close', function () {
                        // The event arrives a moment after close(); skip it if the calendar was reopened since.
                        if (calendarDialog.open) return;
                        clearInterval(cal.timer);
                        cal.timer = null;
                        cal.request++;     // ignore any response still on its way
                    });

                    document.addEventListener('visibilitychange', function () {
                        if (!document.hidden && calendarDialog.open && cal.api) cal.api.refetchEvents();
                    });

                    document.querySelectorAll('[data-calendar]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            openCalendar(button.dataset.calendar, new Date(), null);
                        });
                    });

                    const reopen = <?= js_value($form_state) ?>;
                    if (reopen) {
                        openBooking(reopen.values.equipment_id, reopen.values, reopen.errors);
                    }
                })();
            </script>

        <?php else: ?>

            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-white">Request history</h1>
                    <p class="mt-1 text-sm text-ink-300">
                        Every booking request you've sent, newest first. You can cancel a pending or approved request until it starts.
                    </p>
                </div>

                <form method="GET" action="dashboard.php" role="search" class="relative w-full shrink-0 sm:w-64">
                    <input type="hidden" name="tab" value="history">
                    <?php if ($status_filter !== ''): ?>
                        <input type="hidden" name="status" value="<?= $status_filter ?>">
                    <?php endif; ?>
                    <svg class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>
                    </svg>
                    <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" maxlength="100"
                           placeholder="Search by equipment or tag" aria-label="Search your requests by equipment name or asset tag"
                           class="block w-full rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-3 pl-10 text-sm text-white placeholder:text-ink-300 transition
                                  hover:border-ink-600
                                  focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                </form>
            </div>

            <?php if ($flash): ?>
                <p role="status"
                   class="mt-5 rounded-xl border px-4 py-3 text-sm
                          <?= $flash['type'] === 'success' ? 'border-success-800 bg-success-950 text-success-400' : 'border-danger-800 bg-danger-950 text-danger-400' ?>">
                    <?= htmlspecialchars($flash['text']) ?>
                </p>
            <?php endif; ?>

            <?php if ($load_error): ?>
                <p role="alert" class="mt-5 rounded-xl border border-danger-800 bg-danger-950 px-4 py-3 text-sm text-danger-400">
                    Couldn't load your requests. Please reload the page in a moment.
                </p>
            <?php endif; ?>

            <nav aria-label="Filter by status" class="mt-5 flex flex-wrap gap-2 text-sm">
                <?php foreach (array_merge([''], STATUSES) as $option): ?>
                    <?php $current = $option === $status_filter; ?>
                    <a href="<?= htmlspecialchars(history_url($search, $option)) ?>"
                       class="inline-flex items-center gap-2 rounded-full border px-3 py-1.5 font-medium whitespace-nowrap transition
                              focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                              <?= $current ? 'border-accent-500 bg-ink-800 text-accent-400' : 'border-ink-700 bg-ink-850 text-ink-300 hover:border-ink-600 hover:text-white' ?>"
                       <?= $current ? 'aria-current="true"' : '' ?>>
                        <?= $option === '' ? 'All' : $option ?>
                        <span class="text-xs <?= $current ? 'text-accent-300' : 'text-ink-400' ?>"><?= (int)($option === '' ? $all_count : ($counts[$option] ?? 0)) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="mt-4 overflow-hidden rounded-xl border border-ink-700 bg-ink-850">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[880px] text-left text-sm">
                        <thead class="bg-ink-800 text-ink-300">
                            <tr>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Request</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Equipment</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">When</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Purpose</th>
                                <th scope="col" class="px-4 py-3.5 font-medium whitespace-nowrap">Status</th>
                                <th scope="col" class="px-4 py-3.5 text-right font-medium whitespace-nowrap">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$rows && !$load_error): ?>
                                <tr class="border-t border-ink-700">
                                    <td colspan="6" class="px-4 py-10 text-center text-ink-300">
                                        <?php if ($search !== ''): ?>
                                            No requests match “<?= htmlspecialchars($search) ?>”.
                                            <a href="<?= htmlspecialchars(history_url('', $status_filter)) ?>"
                                               class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear search</a>
                                        <?php elseif ($status_filter !== ''): ?>
                                            You have no <?= strtolower($status_filter) ?> requests.
                                            <a href="<?= htmlspecialchars(history_url('', '')) ?>"
                                               class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Show all</a>
                                        <?php else: ?>
                                            You haven't sent any booking requests yet.
                                            <a href="dashboard.php?tab=catalog"
                                               class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Browse equipment</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($rows as $row): ?>
                                <tr class="border-t border-ink-700 align-top transition-colors hover:bg-ink-800/40">
                                    <td class="px-4 py-4 whitespace-nowrap">
                                        <span class="font-semibold text-white"><?= $row['label'] ?></span>
                                        <span class="block text-xs text-ink-400">Sent <?= $row['created'] ?></span>
                                    </td>
                                    <td class="px-4 py-4">
                                        <span class="font-semibold text-white"><?= htmlspecialchars($row['equipment_name']) ?></span>
                                        <span class="block text-xs text-ink-400"><?= htmlspecialchars($row['asset_tag']) ?></span>
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap">
                                        <span class="text-white"><?= htmlspecialchars($row['range']) ?></span>
                                        <span class="block text-xs text-ink-400"><?= htmlspecialchars($row['duration']) ?></span>
                                    </td>
                                    <td class="max-w-xs px-4 py-4">
                                        <p class="line-clamp-2" title="<?= htmlspecialchars($row['purpose']) ?>"><?= htmlspecialchars($row['purpose']) ?></p>
                                    </td>
                                    <td class="max-w-xs px-4 py-4" id="status-<?= $row['id'] ?>">
                                        <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap <?= $request_colors[$row['status']] ?? $request_colors['Cancelled'] ?>">
                                            <?= htmlspecialchars($row['status']) ?>
                                        </span>
                                        <?php foreach ($row['notes'] as [$tone, $text]): ?>
                                            <span class="mt-1.5 block text-xs <?= $note_colors[$tone] ?> <?= $tone === 'muted' ? 'whitespace-nowrap' : '' ?>"><?= htmlspecialchars($text) ?></span>
                                        <?php endforeach; ?>
                                        <?php if ($row['status'] === 'Rejected' && $row['rejection_reason'] !== null): ?>
                                            <p class="mt-1.5 text-xs text-ink-300">“<?= htmlspecialchars($row['rejection_reason']) ?>”</p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-4 text-right whitespace-nowrap">
                                        <?php if ($row['can_cancel']): ?>
                                            <button type="button" data-cancel="<?= $row['id'] ?>"
                                                    aria-label="Cancel <?= $row['label'] ?>" aria-describedby="status-<?= $row['id'] ?>"
                                                    class="cursor-pointer rounded-md border border-danger-800 bg-ink-900 px-3 py-1.5 text-xs font-semibold whitespace-nowrap text-danger-400 transition
                                                           hover:border-danger-400 hover:bg-danger-950
                                                           focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400">Cancel</button>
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
                <div class="mt-4 flex flex-col gap-3 text-sm text-ink-300 sm:flex-row sm:items-center sm:justify-between">
                    <p>Showing <?= $first ?>–<?= $last ?> of <?= $total ?> <?= $total === 1 ? 'request' : 'requests' ?></p>

                    <?php if ($pages > 1): ?>
                        <nav aria-label="Pages" class="flex items-center gap-2">
                            <?php if ($page > 1): ?>
                                <a href="<?= htmlspecialchars(history_url($search, $status_filter, $page - 1)) ?>" rel="prev"
                                   class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 font-semibold text-white transition
                                          hover:border-ink-600 hover:bg-ink-800
                                          focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Previous</a>
                            <?php else: ?>
                                <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 font-semibold text-ink-400 opacity-50">Previous</span>
                            <?php endif; ?>

                            <span class="px-2 whitespace-nowrap" aria-current="page">Page <?= $page ?> of <?= $pages ?></span>

                            <?php if ($page < $pages): ?>
                                <a href="<?= htmlspecialchars(history_url($search, $status_filter, $page + 1)) ?>" rel="next"
                                   class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 font-semibold text-white transition
                                          hover:border-ink-600 hover:bg-ink-800
                                          focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Next</a>
                            <?php else: ?>
                                <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 font-semibold text-ink-400 opacity-50">Next</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <dialog id="cancel-dialog" aria-labelledby="cancel-title" aria-describedby="cancel-summary cancel-note"
                    class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                           backdrop:bg-ink-950/70 backdrop:backdrop-blur-sm">
                <form id="cancel-form" action="process_cancel.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="reservation_id" id="cancel-id" value="">
                    <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">

                    <div class="px-5 pt-5 pb-4 sm:px-6">
                        <h2 id="cancel-title" class="text-lg font-bold tracking-tight text-white">
                            Cancel <span id="cancel-label"></span>?
                        </h2>
                        <p id="cancel-summary" class="mt-2 text-sm text-white"></p>
                        <p id="cancel-note" class="mt-2 text-sm text-ink-300"></p>
                    </div>

                    <div class="flex flex-wrap justify-end gap-3 border-t border-ink-700 px-5 py-4 sm:px-6">
                        <button type="button" data-close-dialog
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2.5 text-sm font-semibold whitespace-nowrap text-white transition
                                       hover:border-ink-600 hover:bg-ink-800
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Keep request</button>
                        <button type="submit" id="cancel-submit"
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-danger-400 px-4 py-2.5 text-sm font-semibold whitespace-nowrap text-ink-950 transition
                                       hover:bg-danger-300
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850
                                       disabled:cursor-wait disabled:opacity-60">Cancel request</button>
                    </div>
                </form>
            </dialog>

            <script>
                (function () {
                    const REQUESTS = <?= js_value((object)$cancel_data) ?>;

                    const dialog = document.getElementById('cancel-dialog');
                    const form   = document.getElementById('cancel-form');
                    const submit = document.getElementById('cancel-submit');

                    function openCancel(id) {
                        const request = REQUESTS[id];
                        if (!request) return;

                        document.getElementById('cancel-id').value            = id;
                        document.getElementById('cancel-label').textContent   = request.label;
                        document.getElementById('cancel-summary').textContent = request.summary;
                        document.getElementById('cancel-note').textContent    = request.approved
                            ? 'Your approved booking is released and the time opens up for others. You can\'t undo this.'
                            : 'The lab admin won\'t review it any more. You can\'t undo this.';
                        submit.disabled = false;
                        dialog.showModal();
                    }

                    document.querySelectorAll('[data-cancel]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            openCancel(button.dataset.cancel);
                        });
                    });

                    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            button.closest('dialog').close();
                        });
                    });

                    // One click is enough: a second POST would only report that it's already cancelled.
                    form.addEventListener('submit', function () {
                        submit.disabled = true;
                    });
                })();
            </script>

        <?php endif; ?>

    </main>

</body>
</html>
