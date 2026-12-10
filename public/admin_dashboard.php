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

    $tab = $_GET['tab'] ?? 'users';
    if (!is_string($tab) || !isset($sections[$tab])) {
        $tab = 'users';
    }
    if ($tab === 'equipment' || $tab === 'approvals') {
        header('Location: ' . $sections[$tab][1]);
        exit;
    }

    function get_string($key) {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    $per_page = 10;
    $filters  = [
        'q'      => mb_substr(trim(get_string('q')), 0, 100),
        'role'   => get_string('role'),
        'status' => get_string('status'),
    ];
    if (!in_array($filters['role'], ['Admin', 'Researcher', 'Student'], true)) {
        $filters['role'] = '';
    }
    if (!in_array($filters['status'], ['Active', 'Inactive'], true)) {
        $filters['status'] = '';
    }
    $filtering = $filters['q'] !== '' || $filters['role'] !== '' || $filters['status'] !== '';
    $page      = max(1, (int)get_string('page'));
    $pages     = 1;
    $total     = 0;

    function users_url($filters, $page = 1) {
        $query = ['tab' => 'users'] + array_filter($filters, 'strlen');
        if ($page > 1) {
            $query['page'] = $page;
        }
        return 'admin_dashboard.php?' . http_build_query($query);
    }

    // Reports cover whole days, "from" to "to" inclusive, and stop at the current time: they describe
    // what has happened, so nothing after now counts. The default is the last 30 days.
    const REPORT_PRESETS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months'];
    const WEEKDAYS       = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    // One hue, dim to bright on the dark surface; index 0 is an empty slot.
    const HEAT_LEVELS    = ['bg-ink-800', 'bg-accent-400/20', 'bg-accent-400/40', 'bg-accent-400/60', 'bg-accent-400/80', 'bg-accent-400'];

    function parse_day($value) {
        $day    = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $day && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) ? $day : null;
    }

    function reports_url($from, $to) {
        return 'admin_dashboard.php?' . http_build_query(['tab' => 'reports', 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
    }

    function describe_period($from, $to) {
        if ($from == $to) {
            return $from->format('j M Y');
        }
        return $from->format($from->format('Y') === $to->format('Y') ? 'j M' : 'j M Y') . ' – ' . $to->format('j M Y');
    }

    function hours_value($minutes) {
        $hours = round($minutes / 60, 1);
        return $hours == floor($hours) ? number_format($hours) : number_format($hours, 1);
    }

    function hours_label($minutes) {
        $value = hours_value($minutes);
        return $value . ($value === '1' ? ' hr' : ' hrs');
    }

    function count_label($count, $one, $many) {
        return number_format($count) . ' ' . ($count === 1 ? $one : $many);
    }

    function approval_rate($approved, $rejected) {
        return $approved + $rejected > 0 ? round(100 * $approved / ($approved + $rejected)) . '%' : '—';
    }

    $now          = new DateTimeImmutable();
    $today        = $now->setTime(0, 0);
    $report_from  = $today->modify('-29 days');
    $report_to    = $today;
    $period_error = null;
    if ($tab === 'reports' && (get_string('from') !== '' || get_string('to') !== '')) {
        $from = parse_day(get_string('from'));
        $to   = parse_day(get_string('to'));
        if (!$from || !$to) {
            $period_error = 'Choose both a start and an end date. Showing the last 30 days instead.';
        } elseif ($from > $to) {
            $period_error = 'The start date must be on or before the end date. Showing the last 30 days instead.';
        } elseif ($from > $today) {
            $period_error = "The period can't start in the future. Showing the last 30 days instead.";
        } else {
            $report_from = $from;
            $report_to   = min($to, $today);
        }
    }
    $window_start = $report_from;
    $window_end   = min($report_to->modify('+1 day'), $now);
    $report_days  = $report_from->diff($report_to)->days + 1;

    $blank_group    = ['requests' => 0, 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0, 'Cancelled' => 0, 'minutes' => 0, 'bookings' => 0];
    $groups         = ['Student' => $blank_group, 'Researcher' => $blank_group];
    $request_counts = ['Pending' => 0, 'Approved' => 0, 'Rejected' => 0, 'Cancelled' => 0];
    $categories     = [];
    $equipment_rows = [];
    $total_minutes  = 0;
    $total_bookings = 0;
    $heat           = array_fill(1, 7, array_fill(0, 24, ['minutes' => 0, 'bookings' => 0]));

    $my_id      = (int)($_SESSION['user_id'] ?? 0);
    $users      = [];
    $load_error = false;

    try {
        $pdo = open_db_connection();
        $stmt = $pdo->prepare('SELECT username, role, status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([$my_id]);
        $me = $stmt->fetch();
        if (!$me || $me['role'] !== 'Admin' || $me['status'] !== 'Active') {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account no longer has admin access. Sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($me);

        if ($tab === 'users') {
            $where  = [];
            $params = [];
            if ($filters['q'] !== '') {
                $where[] = '(username LIKE ? OR email LIKE ?)';
                $like    = '%' . addcslashes($filters['q'], '%_\\') . '%';
                array_push($params, $like, $like);
            }
            if ($filters['role'] !== '') {
                $where[]  = 'role = ?';
                $params[] = $filters['role'];
            }
            if ($filters['status'] !== '') {
                $where[]  = 'status = ?';
                $params[] = $filters['status'];
            }
            $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users {$where_sql}");
            $stmt->execute($params);
            $total = (int)$stmt->fetchColumn();

            $pages = max(1, (int)ceil($total / $per_page));
            $page  = min($page, $pages);

            $stmt = $pdo->prepare(
                "SELECT user_id, username, email, role, status FROM users {$where_sql}
                 ORDER BY user_id LIMIT ? OFFSET ?"
            );
            foreach ($params as $i => $value) {
                $stmt->bindValue($i + 1, $value);
            }
            $stmt->bindValue(count($params) + 1, $per_page, PDO::PARAM_INT);
            $stmt->bindValue(count($params) + 2, ($page - 1) * $per_page, PDO::PARAM_INT);
            $stmt->execute();
            $users = $stmt->fetchAll();
        } elseif ($tab === 'reports') {
            $now_sql = $now->format('Y-m-d H:i:s');

            // Cumulative hours per item: every approved booking so far, counted up to now.
            $stmt = $pdo->prepare(
                "SELECT e.equipment_id, e.name, e.asset_tag, e.category, e.status,
                        COALESCE(SUM(TIMESTAMPDIFF(MINUTE, r.start_time, LEAST(r.end_time, ?))), 0) AS all_minutes
                 FROM equipment e
                 LEFT JOIN reservations r
                        ON r.equipment_id = e.equipment_id AND r.status = 'Approved' AND r.start_time < ?
                 GROUP BY e.equipment_id, e.name, e.asset_tag, e.category, e.status"
            );
            $stmt->execute([$now_sql, $now_sql]);
            foreach ($stmt->fetchAll() as $row) {
                $equipment_rows[(int)$row['equipment_id']] = $row + ['minutes' => 0, 'bookings' => 0];
                $categories[$row['category']] = ['minutes' => 0, 'bookings' => 0];
            }

            // Hours in the period: approved bookings, clipped to the window.
            $stmt = $pdo->prepare(
                "SELECT r.equipment_id, r.start_time, r.end_time, e.category, u.role
                 FROM reservations r
                 JOIN equipment e ON e.equipment_id = r.equipment_id
                 JOIN users u ON u.user_id = r.user_id
                 WHERE r.status = 'Approved' AND r.start_time < ? AND r.end_time > ?"
            );
            $stmt->execute([$window_end->format('Y-m-d H:i:s'), $window_start->format('Y-m-d H:i:s')]);
            foreach ($stmt->fetchAll() as $row) {
                $start   = max(new DateTimeImmutable($row['start_time']), $window_start);
                $end     = min(new DateTimeImmutable($row['end_time']), $window_end);
                $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
                if ($minutes <= 0) {
                    continue;
                }

                $total_minutes += $minutes;
                $total_bookings++;
                $equipment_rows[(int)$row['equipment_id']]['minutes'] += $minutes;
                $equipment_rows[(int)$row['equipment_id']]['bookings']++;
                $categories[$row['category']]['minutes'] += $minutes;
                $categories[$row['category']]['bookings']++;
                $groups[$row['role']] = $groups[$row['role']] ?? $blank_group;
                $groups[$row['role']]['minutes'] += $minutes;
                $groups[$row['role']]['bookings']++;

                // Split the booking at each clock hour for the peak-times grid.
                for ($cursor = $start; $cursor < $end; $cursor = $next) {
                    $next  = min($cursor->setTime((int)$cursor->format('G') + 1, 0), $end);
                    $piece = intdiv($next->getTimestamp() - $cursor->getTimestamp(), 60);
                    if ($piece > 0) {
                        $heat[(int)$cursor->format('N')][(int)$cursor->format('G')]['minutes'] += $piece;
                        $heat[(int)$cursor->format('N')][(int)$cursor->format('G')]['bookings']++;
                    }
                }
            }

            // Requests are counted by the day they were sent, whatever happened to them since.
            $stmt = $pdo->prepare(
                "SELECT u.role, r.status, COUNT(*) AS n
                 FROM reservations r JOIN users u ON u.user_id = r.user_id
                 WHERE r.created_at >= ? AND r.created_at < ?
                 GROUP BY u.role, r.status"
            );
            $stmt->execute([$report_from->format('Y-m-d H:i:s'), $report_to->modify('+1 day')->format('Y-m-d H:i:s')]);
            foreach ($stmt->fetchAll() as $row) {
                $groups[$row['role']] = $groups[$row['role']] ?? $blank_group;
                $groups[$row['role']][$row['status']] += (int)$row['n'];
                $groups[$row['role']]['requests']     += (int)$row['n'];
                $request_counts[$row['status']]       += (int)$row['n'];
            }
        }
    } catch (\PDOException $e) {
        error_log('Admin dashboard DB error: ' . $e->getMessage());
        $load_error = true;
        $me = ['username' => $_SESSION['username'] ?? ''];
    }

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $flash      = $_SESSION['users_flash'] ?? null;
    $form_state = $_SESSION['users_form'] ?? null;
    unset($_SESSION['users_flash'], $_SESSION['users_form']);

    $back_query = http_build_query(array_filter($filters, 'strlen') + ($page > 1 ? ['page' => $page] : []));

    // Shape the report for the template: busiest first, then by name.
    uksort($categories, function ($a, $b) use ($categories) {
        return [$categories[$b]['minutes'], $a] <=> [$categories[$a]['minutes'], $b];
    });
    uasort($equipment_rows, function ($a, $b) {
        return [$b['minutes'], (int)$b['all_minutes'], $a['name']] <=> [$a['minutes'], (int)$a['all_minutes'], $b['name']];
    });
    $max_category_minutes  = max(array_merge([0], array_column($categories, 'minutes')));
    $max_equipment_minutes = max(array_merge([0], array_column($equipment_rows, 'minutes')));

    // Peak times: always show 08:00–18:00, widened to any hour a booking ran in.
    $heat_max    = 0;
    $hour_first  = 8;
    $hour_last   = 17;
    $day_totals  = array_fill(1, 7, 0);
    $hour_totals = array_fill(0, 24, 0);
    $slots       = [];
    foreach ($heat as $day => $hours) {
        foreach ($hours as $hour => $cell) {
            if ($cell['minutes'] === 0) {
                continue;
            }
            $heat_max            = max($heat_max, $cell['minutes']);
            $hour_first          = min($hour_first, $hour);
            $hour_last           = max($hour_last, $hour);
            $day_totals[$day]   += $cell['minutes'];
            $hour_totals[$hour] += $cell['minutes'];
            $slots[]             = ['day' => $day, 'hour' => $hour] + $cell;
        }
    }
    usort($slots, function ($a, $b) {
        return [$b['minutes'], $b['bookings'], $a['day'], $a['hour']] <=> [$a['minutes'], $a['bookings'], $b['day'], $b['hour']];
    });
    $busiest_slots = array_slice($slots, 0, 5);
    $busiest_day   = $heat_max ? array_search(max($day_totals), $day_totals, true) : null;
    $busiest_hour  = $heat_max ? array_search(max($hour_totals), $hour_totals, true) : null;

    function heat_level($minutes, $max) {
        return $minutes > 0 ? max(1, min(5, (int)ceil($minutes / $max * 5))) : 0;
    }

    function slot_label($day, $hour) {
        return mb_substr(WEEKDAYS[$day], 0, 3) . ' ' . sprintf('%02d:00–%02d:00', $hour, ($hour + 1) % 24);
    }

    function bar_width($minutes, $max) {
        // A small non-zero value still shows a sliver; zero draws nothing.
        return $minutes > 0 && $max > 0 ? max(1.5, round(100 * $minutes / $max, 1)) : 0;
    }

    $reviewed_count = $request_counts['Approved'] + $request_counts['Rejected'];
    $request_total  = array_sum($request_counts);

    $equipment_status_colors = [
        'Available'      => 'text-success-400',
        'Maintenance'    => 'text-warning-400',
        'Decommissioned' => 'text-ink-400',
    ];

    $role_colors = [
        'Admin'      => 'text-role-admin',
        'Researcher' => 'text-role-researcher',
        'Student'    => 'text-role-student',
    ];

    $status_colors = [
        'Active'   => 'border-success-800 bg-success-950 text-success-400',
        'Inactive' => 'border-ink-700 bg-ink-800 text-ink-300',
    ];

    $role_options = [
        'Student'    => '4 hrs / booking',
        'Researcher' => '12 hrs / booking',
        'Admin'      => 'No bookings',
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
    <title><?= $sections[$tab][0] ?> - Lab Admin</title>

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

            --color-danger-300: #f19a92;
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

        <?php if ($tab === 'users'): ?>

            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-3xl font-bold tracking-tight text-white">User accounts</h1>
                    <p class="mt-2 text-ink-300">Roles set the longest booking each person can make.</p>
                </div>
                <button type="button" id="open-add-user"
                        class="inline-flex shrink-0 cursor-pointer items-center gap-2 self-start rounded-lg bg-accent-500 px-5 py-3 text-base font-semibold whitespace-nowrap text-ink-950 transition sm:self-auto
                               hover:bg-accent-400
                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-950">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 5v14"/><path d="M5 12h14"/>
                    </svg>
                    Add user account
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
                    Couldn't load user accounts. Check that MySQL is running, then reload the page.
                </p>
            <?php endif; ?>

            <form method="GET" action="admin_dashboard.php" role="search" aria-label="Filter user accounts"
                  class="mt-6 flex flex-col gap-3 text-sm md:flex-row md:items-center md:text-base">
                <input type="hidden" name="tab" value="users">

                <div class="relative min-w-0 flex-1">
                    <svg class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>
                    </svg>
                    <input type="search" name="q" value="<?= htmlspecialchars($filters['q']) ?>" maxlength="100"
                           placeholder="Search username or email" aria-label="Search by username or email"
                           class="block w-full rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-3 pl-10 text-white placeholder:text-ink-400 transition
                                  hover:border-ink-600
                                  focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                </div>

                <div class="grid grid-cols-2 gap-3 md:flex">
                    <div class="relative">
                        <select name="role" aria-label="Filter by role" data-auto-submit
                                class="block w-full cursor-pointer appearance-none rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-10 pl-3 text-white transition md:w-44
                                       hover:border-ink-600
                                       focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                            <option value="">All roles</option>
                            <?php foreach (['Admin', 'Researcher', 'Student'] as $option): ?>
                                <option value="<?= $option ?>" <?= $filters['role'] === $option ? 'selected' : '' ?>><?= $option ?></option>
                            <?php endforeach; ?>
                        </select>
                        <svg class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ink-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m6 9 6 6 6-6"/>
                        </svg>
                    </div>

                    <div class="relative">
                        <select name="status" aria-label="Filter by status" data-auto-submit
                                class="block w-full cursor-pointer appearance-none rounded-lg border border-ink-700 bg-ink-850 py-2.5 pr-10 pl-3 text-white transition md:w-44
                                       hover:border-ink-600
                                       focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                            <option value="">All statuses</option>
                            <?php foreach (['Active', 'Inactive'] as $option): ?>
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
                        <a href="admin_dashboard.php?tab=users"
                           class="font-semibold whitespace-nowrap text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="mt-4 overflow-hidden rounded-2xl border border-ink-700 bg-ink-850">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px] text-left text-sm md:text-base">
                        <thead class="bg-ink-800 text-ink-300">
                            <tr>
                                <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">User ID</th>
                                <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Username</th>
                                <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Email</th>
                                <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Role</th>
                                <th scope="col" class="px-5 py-3.5 font-medium whitespace-nowrap">Status</th>
                                <th scope="col" class="px-5 py-3.5 text-right font-medium whitespace-nowrap">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$users && !$load_error): ?>
                                <tr class="border-t border-ink-700">
                                    <td colspan="6" class="px-5 py-10 text-center text-ink-300">
                                        <?php if ($filtering): ?>
                                            No accounts match your search.
                                            <a href="admin_dashboard.php?tab=users"
                                               class="ml-1 font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Clear filters</a>
                                        <?php else: ?>
                                            No user accounts yet.
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($users as $user): ?>
                                <tr class="border-t border-ink-700 transition-colors hover:bg-ink-800/40">
                                    <td class="px-5 py-4 text-ink-300"><?= sprintf('U-%03d', $user['user_id']) ?></td>
                                    <td class="px-5 py-4 font-semibold text-white">
                                        <?= htmlspecialchars($user['username']) ?>
                                        <?php if ((int)$user['user_id'] === $my_id): ?>
                                            <span class="ml-1 text-sm font-normal text-ink-400">(you)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-5 py-4"><?= htmlspecialchars($user['email']) ?></td>
                                    <td class="px-5 py-4">
                                        <span class="inline-flex items-center gap-2 font-medium <?= $role_colors[$user['role']] ?? 'text-ink-300' ?>">
                                            <span class="size-2.5 rounded-full bg-current" aria-hidden="true"></span>
                                            <?= htmlspecialchars($user['role']) ?>
                                        </span>
                                    </td>
                                    <td class="px-5 py-4">
                                        <span class="inline-flex items-center rounded-full border px-3 py-0.5 text-xs font-semibold whitespace-nowrap md:text-sm <?= $status_colors[$user['status']] ?? $status_colors['Inactive'] ?>">
                                            <?= htmlspecialchars($user['status']) ?>
                                        </span>
                                    </td>
                                    <td class="px-5 py-4 text-right">
                                        <button type="button" data-edit-user="<?= (int)$user['user_id'] ?>"
                                                aria-label="Edit <?= htmlspecialchars($user['username']) ?>"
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
                    $last  = $first + count($users) - 1;
                ?>
                <div class="mt-4 flex flex-col gap-3 text-sm text-ink-300 sm:flex-row sm:items-center sm:justify-between md:text-base">
                    <p>
                        Showing <?= $first ?>–<?= $last ?> of <?= $total ?> <?= $total === 1 ? 'account' : 'accounts' ?>
                    </p>

                    <?php if ($pages > 1): ?>
                        <nav aria-label="Pages" class="flex items-center gap-2">
                            <?php if ($page > 1): ?>
                                <a href="<?= htmlspecialchars(users_url($filters, $page - 1)) ?>" rel="prev"
                                   class="inline-flex items-center rounded-lg border border-ink-700 bg-ink-900 px-3 py-1.5 text-sm font-semibold text-white transition
                                          hover:border-ink-600 hover:bg-ink-800
                                          focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Previous</a>
                            <?php else: ?>
                                <span aria-disabled="true" class="inline-flex items-center rounded-lg border border-ink-700 px-3 py-1.5 text-sm font-semibold text-ink-400 opacity-50">Previous</span>
                            <?php endif; ?>

                            <span class="px-2 whitespace-nowrap" aria-current="page">Page <?= $page ?> of <?= $pages ?></span>

                            <?php if ($page < $pages): ?>
                                <a href="<?= htmlspecialchars(users_url($filters, $page + 1)) ?>" rel="next"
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

            <dialog id="user-dialog" aria-labelledby="user-dialog-title"
                    class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-[40rem] rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                           backdrop:bg-ink-950/70 backdrop:backdrop-blur-sm">
                <form id="user-form" action="process_user.php" method="POST" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" id="user-action" value="create">
                    <input type="hidden" name="user_id" id="user-id" value="">
                    <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">

                    <div class="flex items-start justify-between gap-4 border-b border-ink-700 px-5 pt-6 pb-5 sm:px-7 sm:pt-7 sm:pb-6">
                        <div>
                            <h2 id="user-dialog-title" class="text-2xl font-bold tracking-tight text-white">Add user account</h2>
                            <p id="user-dialog-subtitle" class="mt-1 text-ink-300">A new ID is assigned when you save.</p>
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
                            <label for="user-username" class="mb-2 block font-semibold text-white">Username</label>
                            <input type="text" id="user-username" name="username" placeholder="r_vance"
                                   maxlength="50" autocomplete="off" spellcheck="false" aria-describedby="user-username-error"
                                   class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white placeholder:text-ink-400 transition
                                          hover:border-ink-600
                                          focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                          aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                            <p id="user-username-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </div>

                        <div>
                            <label for="user-email" class="mb-2 block font-semibold text-white">Email</label>
                            <input type="email" id="user-email" name="email" placeholder="rvance@student.edu"
                                   maxlength="100" autocomplete="off" spellcheck="false" aria-describedby="user-email-error"
                                   class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-4 py-3 text-base text-white placeholder:text-ink-400 transition
                                          hover:border-ink-600
                                          focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                          aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                            <p id="user-email-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </div>

                        <div>
                            <label for="user-password" id="user-password-label" class="mb-2 block font-semibold text-white">Temporary password</label>
                            <div class="relative">
                                <input type="password" id="user-password" name="password"
                                       autocomplete="new-password" aria-describedby="user-password-hint user-password-error"
                                       class="block w-full rounded-lg border border-ink-700 bg-ink-800 py-3 pr-20 pl-4 text-base text-white placeholder:text-ink-400 transition
                                              hover:border-ink-600
                                              focus:border-accent-500 focus:ring-3 focus:ring-accent-500/30 focus:outline-none
                                              aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30">
                                <button type="button" id="user-password-toggle" aria-label="Show password"
                                        class="absolute inset-y-0 right-0 cursor-pointer px-4 text-sm font-semibold text-accent-400 transition
                                               hover:text-accent-300 focus:outline-none focus-visible:underline">Show</button>
                            </div>
                            <p id="user-password-hint" class="mt-2 text-sm text-ink-300">At least 8 characters. They'll choose their own password the first time they sign in.</p>
                            <p id="user-password-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </div>

                        <fieldset id="user-role-field" class="min-w-0">
                            <legend class="mb-2 block font-semibold text-white">Role type</legend>
                            <div class="grid gap-3 sm:grid-cols-3">
                                <?php foreach ($role_options as $value => $detail): ?>
                                    <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-ink-700 px-4 py-3.5 transition
                                                  hover:border-ink-600
                                                  has-[:checked]:border-accent-500 has-[:checked]:bg-ink-800
                                                  has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-accent-500/30
                                                  has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-60">
                                        <input type="radio" name="role" value="<?= $value ?>" <?= $value === 'Student' ? 'checked' : '' ?>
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
                            <p id="user-role-error" class="mt-2 text-sm text-danger-400" hidden></p>
                        </fieldset>

                        <p id="user-self-note" class="text-sm text-ink-400" hidden>
                            This is your own account, so its role is locked.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-3 border-t border-ink-700 px-5 py-5 sm:px-7">
                        <button type="button" id="user-deactivate" hidden
                                class="mr-auto cursor-pointer rounded-lg py-2 text-base font-semibold text-danger-400 transition
                                       hover:text-danger-300
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400">Deactivate account</button>
                        <button type="submit" id="user-reactivate" form="status-form" name="action" value="reactivate" hidden
                                class="mr-auto cursor-pointer rounded-lg py-2 text-base font-semibold text-accent-400 transition
                                       hover:text-accent-300
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Reactivate account</button>
                        <button type="button" data-close-dialog
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-5 py-3 text-base font-semibold whitespace-nowrap text-white transition
                                       hover:border-ink-600 hover:bg-ink-800
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                        <button type="submit" id="user-submit"
                                class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-5 py-3 text-base font-semibold whitespace-nowrap text-ink-950 transition
                                       hover:bg-accent-400
                                       focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Save user account</button>
                    </div>
                </form>
            </dialog>

            <dialog id="deactivate-dialog" aria-labelledby="deactivate-dialog-title"
                    class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl border border-ink-700 bg-ink-850 text-ink-100 shadow-2xl shadow-black/50
                           backdrop:bg-ink-950/60">
                <div class="px-6 pt-6 pb-5">
                    <h2 id="deactivate-dialog-title" class="text-xl font-bold tracking-tight text-white">
                        Deactivate <span id="deactivate-username"></span>?
                    </h2>
                    <p class="mt-2 text-ink-300">
                        They won't be able to sign in. Their account and reservation history stay on record,
                        and you can reactivate them at any time.
                    </p>
                </div>

                <div class="flex flex-wrap justify-end gap-3 border-t border-ink-700 px-6 py-4">
                    <button type="button" data-close-dialog
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Cancel</button>
                    <button type="submit" form="status-form" name="action" value="deactivate"
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-danger-400 px-5 py-2.5 text-base font-semibold whitespace-nowrap text-ink-950 transition
                                   hover:bg-danger-300
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-danger-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-850">Deactivate account</button>
                </div>
            </dialog>

            <form id="status-form" action="process_user.php" method="POST" hidden>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="user_id" id="status-user-id" value="">
                <input type="hidden" name="back" value="<?= htmlspecialchars($back_query) ?>">
            </form>

            <script>
                (function () {
                    const USERS = <?= js_value((object)array_column($users, null, 'user_id')) ?>;
                    const MY_ID = <?= $my_id ?>;

                    const MODES = {
                        create: {
                            title:         'Add user account',
                            submit:        'Save user account',
                            passwordLabel: 'Temporary password',
                            passwordHint:  'At least 8 characters. They\'ll choose their own password the first time they sign in.',
                        },
                        update: {
                            title:         'Edit user account',
                            submit:        'Save changes',
                            passwordLabel: 'New temporary password',
                            passwordHint:  'Leave blank to keep the current password. A new one needs at least 8 characters, and they\'ll choose their own at their next sign-in.',
                        },
                        self: {
                            passwordLabel: 'New password',
                            passwordHint:  'Leave blank to keep your current password. A new one needs at least 8 characters.',
                        },
                    };

                    const dialog         = document.getElementById('user-dialog');
                    const form           = document.getElementById('user-form');
                    const actionInput    = document.getElementById('user-action');
                    const idInput        = document.getElementById('user-id');
                    const username       = document.getElementById('user-username');
                    const email          = document.getElementById('user-email');
                    const password       = document.getElementById('user-password');
                    const passwordToggle = document.getElementById('user-password-toggle');
                    const passwordHint   = document.getElementById('user-password-hint');
                    const roleField      = document.getElementById('user-role-field');
                    const selfNote       = document.getElementById('user-self-note');
                    const deactivate     = document.getElementById('user-deactivate');
                    const reactivate     = document.getElementById('user-reactivate');
                    const deactivateBox  = document.getElementById('deactivate-dialog');
                    const statusUserId   = document.getElementById('status-user-id');

                    function formatId(id) {
                        return 'U-' + String(id).padStart(3, '0');
                    }

                    function checkRadio(name, value, fallback) {
                        const radios = Array.from(form.querySelectorAll('input[name="' + name + '"]'));
                        const match  = radios.find(function (r) { return r.value === value; })
                                    || radios.find(function (r) { return r.value === fallback; });
                        match.checked = true;
                    }

                    function setPasswordVisible(show) {
                        password.type = show ? 'text' : 'password';
                        passwordToggle.textContent = show ? 'Hide' : 'Show';
                        passwordToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                    }

                    function showErrors(errors) {
                        ['username', 'email', 'password', 'role'].forEach(function (name) {
                            const message = errors[name] || '';
                            const box     = document.getElementById('user-' + name + '-error');
                            const input   = document.getElementById('user-' + name);

                            box.textContent = message;
                            box.hidden = !message;
                            if (input) {
                                if (message) input.setAttribute('aria-invalid', 'true');
                                else input.removeAttribute('aria-invalid');
                            }
                        });
                        passwordHint.hidden = !!errors.password;
                    }

                    function openUserForm(mode, values, errors) {
                        const isUpdate = mode === 'update';
                        const isSelf   = isUpdate && Number(values.user_id) === MY_ID;
                        const saved    = isUpdate ? USERS[values.user_id] : null;
                        const inactive = !!saved && saved.status === 'Inactive';

                        form.reset();
                        setPasswordVisible(false);
                        actionInput.value = mode;
                        idInput.value     = isUpdate ? values.user_id : '';
                        username.value    = values.username || '';
                        email.value       = values.email || '';
                        checkRadio('role', values.role, 'Student');

                        document.getElementById('user-dialog-title').textContent    = MODES[mode].title;
                        document.getElementById('user-dialog-subtitle').textContent = isUpdate
                            ? 'User ID ' + formatId(values.user_id) + (inactive ? ' · Inactive' : '')
                            : 'A new ID is assigned when you save.';
                        document.getElementById('user-submit').textContent = MODES[mode].submit;
                        const passwordText = isSelf ? MODES.self : MODES[mode];
                        document.getElementById('user-password-label').textContent = passwordText.passwordLabel;
                        passwordHint.textContent = passwordText.passwordHint;

                        roleField.disabled = isSelf;
                        selfNote.hidden    = !isSelf;

                        statusUserId.value = isUpdate ? values.user_id : '';
                        deactivate.hidden  = !isUpdate || isSelf || inactive;
                        reactivate.hidden  = !isUpdate || isSelf || !inactive;

                        showErrors(errors || {});
                        dialog.showModal();

                        const firstInvalid = form.querySelector('[aria-invalid="true"]');
                        (firstInvalid || username).focus();
                    }

                    document.getElementById('open-add-user').addEventListener('click', function () {
                        openUserForm('create', {}, {});
                    });

                    document.querySelectorAll('[data-edit-user]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            openUserForm('update', USERS[button.dataset.editUser], {});
                        });
                    });

                    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                        button.addEventListener('click', function () {
                            button.closest('dialog').close();
                        });
                    });

                    passwordToggle.addEventListener('click', function () {
                        setPasswordVisible(password.type === 'password');
                    });

                    [username, email, password].forEach(function (input) {
                        input.addEventListener('input', function () {
                            input.removeAttribute('aria-invalid');
                        });
                    });

                    deactivate.addEventListener('click', function () {
                        const saved = USERS[idInput.value];
                        document.getElementById('deactivate-username').textContent = saved ? saved.username : formatId(idInput.value);
                        deactivateBox.showModal();
                    });

                    form.addEventListener('submit', function (e) {
                        const isCreate = actionInput.value === 'create';
                        const name     = username.value.trim();
                        const errors   = {};

                        if (name === '') {
                            errors.username = 'Enter a username.';
                        } else if (!/^[A-Za-z0-9._-]{3,50}$/.test(name)) {
                            errors.username = 'Use 3–50 letters, numbers, dots, dashes or underscores.';
                        }

                        if (email.value.trim() === '') {
                            errors.email = 'Enter an email address.';
                        } else if (email.validity.typeMismatch) {
                            errors.email = 'Enter a valid email address.';
                        }

                        if (isCreate && password.value === '') {
                            errors.password = 'Enter a password.';
                        } else if (password.value !== '' && password.value.length < 8) {
                            errors.password = 'Use at least 8 characters.';
                        }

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
                        openUserForm(reopen.mode, reopen.values, reopen.errors);
                    }
                })();
            </script>

        <?php else: ?>

            <div>
                <h1 class="text-3xl font-bold tracking-tight text-white">Utilization reports</h1>
                <p class="mt-2 text-ink-300">How much the equipment was used, when it was busiest, and who sent requests.</p>
            </div>

            <?php if ($load_error): ?>
                <p role="alert" class="mt-6 rounded-xl border border-danger-800 bg-danger-950 px-4 py-3 text-danger-400">
                    Couldn't load the reports. Check that MySQL is running, then reload the page.
                </p>
            <?php endif; ?>

            <form method="GET" action="admin_dashboard.php" aria-label="Report period"
                  class="mt-6 flex flex-col gap-4 text-sm md:text-base xl:flex-row xl:items-end xl:justify-between">
                <input type="hidden" name="tab" value="reports">

                <div class="flex flex-wrap gap-2">
                    <?php foreach (REPORT_PRESETS as $days => $label): ?>
                        <?php
                            $preset_from = $today->modify('-' . ($days - 1) . ' days');
                            $current     = $period_error === null && $report_to == $today && $report_from == $preset_from;
                        ?>
                        <a href="<?= htmlspecialchars(reports_url($preset_from, $today)) ?>"
                           class="inline-flex items-center rounded-full border px-3.5 py-1.5 font-medium whitespace-nowrap transition
                                  focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400
                                  <?= $current ? 'border-accent-500 bg-ink-800 text-accent-400' : 'border-ink-700 bg-ink-850 text-ink-300 hover:border-ink-600 hover:text-white' ?>"
                           <?= $current ? 'aria-current="true"' : '' ?>><?= $label ?></a>
                    <?php endforeach; ?>
                </div>

                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <label for="report-from" class="mb-1.5 block text-sm font-medium text-ink-300">From</label>
                        <input type="date" id="report-from" name="from" value="<?= $report_from->format('Y-m-d') ?>" max="<?= $today->format('Y-m-d') ?>" required
                               class="block rounded-lg border border-ink-700 bg-ink-850 px-3 py-2 text-white transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                    </div>
                    <div>
                        <label for="report-to" class="mb-1.5 block text-sm font-medium text-ink-300">To</label>
                        <input type="date" id="report-to" name="to" value="<?= $report_to->format('Y-m-d') ?>" max="<?= $today->format('Y-m-d') ?>" required
                               class="block rounded-lg border border-ink-700 bg-ink-850 px-3 py-2 text-white transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none">
                    </div>
                    <button type="submit"
                            class="inline-flex cursor-pointer items-center justify-center rounded-lg border border-ink-700 bg-ink-900 px-4 py-2 font-semibold whitespace-nowrap text-white transition
                                   hover:border-ink-600 hover:bg-ink-800
                                   focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400">Show period</button>
                </div>
            </form>

            <?php if ($period_error): ?>
                <p role="alert" class="mt-4 text-sm text-danger-400"><?= htmlspecialchars($period_error) ?></p>
            <?php endif; ?>

            <p class="mt-4 text-sm text-ink-300">
                Showing <span class="font-semibold text-white"><?= describe_period($report_from, $report_to) ?></span>
                (<?= count_label($report_days, 'day', 'days') ?>)<?= $report_to == $today ? ', up to ' . $now->format('H:i') . ' today' : '' ?>.
            </p>

            <dl class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-2xl border border-ink-700 bg-ink-850 px-5 py-4">
                    <dt class="text-sm text-ink-300">Equipment hours used</dt>
                    <dd class="mt-1 text-3xl font-semibold tracking-tight text-white"><?= hours_value($total_minutes) ?></dd>
                    <dd class="mt-1 text-sm text-ink-400">
                        <?php $items_used = count(array_filter(array_column($equipment_rows, 'minutes'))); ?>
                        <?= $total_minutes ? 'on ' . $items_used . ' of ' . count_label(count($equipment_rows), 'item', 'items') : 'No approved bookings ran' ?>
                    </dd>
                </div>
                <div class="rounded-2xl border border-ink-700 bg-ink-850 px-5 py-4">
                    <dt class="text-sm text-ink-300">Bookings held</dt>
                    <dd class="mt-1 text-3xl font-semibold tracking-tight text-white"><?= number_format($total_bookings) ?></dd>
                    <dd class="mt-1 text-sm text-ink-400">
                        <?= $total_bookings ? 'Approved bookings that ran, ' . hours_label(intdiv($total_minutes, $total_bookings)) . ' on average' : 'Approved bookings that ran' ?>
                    </dd>
                </div>
                <div class="rounded-2xl border border-ink-700 bg-ink-850 px-5 py-4">
                    <dt class="text-sm text-ink-300">Requests received</dt>
                    <dd class="mt-1 text-3xl font-semibold tracking-tight text-white"><?= number_format($request_total) ?></dd>
                    <dd class="mt-1 text-sm text-ink-400">
                        <?= $request_counts['Approved'] ?> approved · <?= $request_counts['Rejected'] ?> rejected ·
                        <?= $request_counts['Cancelled'] ?> cancelled · <?= $request_counts['Pending'] ?> pending
                    </dd>
                </div>
                <div class="rounded-2xl border border-ink-700 bg-ink-850 px-5 py-4">
                    <dt class="text-sm text-ink-300">Approval rate</dt>
                    <dd class="mt-1 text-3xl font-semibold tracking-tight text-white"><?= approval_rate($request_counts['Approved'], $request_counts['Rejected']) ?></dd>
                    <dd class="mt-1 text-sm text-ink-400">
                        <?= $reviewed_count ? 'of ' . count_label($reviewed_count, 'reviewed request', 'reviewed requests') : 'No requests reviewed yet' ?>
                    </dd>
                </div>
            </dl>

            <section aria-labelledby="peak-title" class="mt-6 rounded-2xl border border-ink-700 bg-ink-850 p-5 md:p-6">
                <div class="flex flex-col gap-1 md:flex-row md:items-baseline md:justify-between md:gap-6">
                    <h2 id="peak-title" class="text-lg font-semibold text-white">Peak booking times</h2>
                    <p class="text-sm text-ink-400">Hours booked in each hour of the week, all equipment together</p>
                </div>

                <?php if (!$heat_max): ?>
                    <p class="mt-6 text-ink-300">No approved bookings ran in this period.</p>
                <?php else: ?>
                    <div class="mt-5 grid gap-8 xl:grid-cols-[minmax(0,1fr)_17rem]">
                        <div class="min-w-0">
                            <!-- relative: the cells' sr-only text is absolutely positioned and must scroll with the grid, not widen the page. -->
                            <div class="relative overflow-x-auto">
                                <table id="heatmap" class="w-full min-w-[560px] border-separate border-spacing-0.5 text-xs">
                                    <caption class="sr-only">Hours booked by weekday and hour of day</caption>
                                    <thead>
                                        <tr>
                                            <td class="w-12"></td>
                                            <?php for ($hour = $hour_first; $hour <= $hour_last; $hour++): ?>
                                                <th scope="col" class="pb-1.5 text-left font-normal text-ink-400 tabular-nums"><?= sprintf('%02d:00', $hour) ?></th>
                                            <?php endfor; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (WEEKDAYS as $day => $day_name): ?>
                                            <tr>
                                                <th scope="row" class="pr-3 text-left font-medium text-ink-300">
                                                    <abbr title="<?= $day_name ?>" class="no-underline"><?= mb_substr($day_name, 0, 3) ?></abbr>
                                                </th>
                                                <?php for ($hour = $hour_first; $hour <= $hour_last; $hour++): ?>
                                                    <?php
                                                        $cell  = $heat[$day][$hour];
                                                        $level = heat_level($cell['minutes'], $heat_max);
                                                        $value = $cell['minutes'] ? hours_label($cell['minutes']) . ' booked' : 'Nothing booked';
                                                        $count = $cell['bookings'] ? count_label($cell['bookings'], 'booking', 'bookings') : '';
                                                    ?>
                                                    <td class="h-8 rounded-sm transition-shadow hover:ring-2 hover:ring-ink-100/70 <?= HEAT_LEVELS[$level] ?>"
                                                        data-slot="<?= slot_label($day, $hour) ?>" data-value="<?= $value ?>" data-count="<?= $count ?>">
                                                        <span class="sr-only"><?= $value ?><?= $count ? ', ' . $count : '' ?></span>
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-400" aria-hidden="true">
                                <span class="tabular-nums">0</span>
                                <?php foreach (HEAT_LEVELS as $class): ?>
                                    <span class="h-3 w-5 rounded-sm <?= $class ?>"></span>
                                <?php endforeach; ?>
                                <span class="whitespace-nowrap tabular-nums"><?= hours_label($heat_max) ?></span>
                                <span class="ml-1 whitespace-nowrap">per hour slot</span>
                            </div>
                        </div>

                        <div>
                            <h3 class="text-sm font-semibold text-white">Busiest slots</h3>
                            <ol class="mt-3 divide-y divide-ink-700 text-sm">
                                <?php foreach ($busiest_slots as $slot): ?>
                                    <li class="flex items-baseline justify-between gap-3 py-2.5">
                                        <span class="whitespace-nowrap text-white"><?= slot_label($slot['day'], $slot['hour']) ?></span>
                                        <span class="text-right whitespace-nowrap text-ink-300 tabular-nums">
                                            <?= hours_label($slot['minutes']) ?> · <?= count_label($slot['bookings'], 'booking', 'bookings') ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                            <p class="mt-3 text-sm text-ink-300">
                                Busiest day: <span class="font-semibold text-white"><?= WEEKDAYS[$busiest_day] ?></span> (<?= hours_label($day_totals[$busiest_day]) ?>).<br>
                                Busiest hour: <span class="font-semibold text-white"><?= sprintf('%02d:00–%02d:00', $busiest_hour, ($busiest_hour + 1) % 24) ?></span> (<?= hours_label($hour_totals[$busiest_hour]) ?>).
                            </p>
                        </div>
                    </div>

                    <div id="heat-tip" role="tooltip" hidden
                         class="pointer-events-none fixed z-20 rounded-lg border border-ink-700 bg-ink-900 px-3 py-2 shadow-xl shadow-black/40">
                        <p data-tip-value class="text-sm font-semibold text-white"></p>
                        <p data-tip-label class="text-xs text-ink-300"></p>
                    </div>
                <?php endif; ?>
            </section>

            <div class="mt-6 grid gap-6 xl:grid-cols-2">
                <section aria-labelledby="category-title" class="min-w-0 rounded-2xl border border-ink-700 bg-ink-850 p-5 md:p-6">
                    <h2 id="category-title" class="text-lg font-semibold text-white">Hours by equipment category</h2>
                    <p class="mt-1 text-sm text-ink-400">Approved bookings that ran in this period</p>

                    <?php if (!$categories): ?>
                        <p class="mt-6 text-ink-300">No equipment in the catalog yet.</p>
                    <?php else: ?>
                        <ul class="mt-5 space-y-4">
                            <?php foreach ($categories as $category => $stats): ?>
                                <li>
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="min-w-0 truncate font-medium text-white"><?= htmlspecialchars($category) ?></span>
                                        <span class="shrink-0 text-sm text-ink-300 tabular-nums">
                                            <span class="font-semibold text-white"><?= hours_label($stats['minutes']) ?></span>
                                            · <?= count_label($stats['bookings'], 'booking', 'bookings') ?>
                                        </span>
                                    </div>
                                    <div class="mt-2 h-2.5" aria-hidden="true">
                                        <div class="h-full rounded-r bg-accent-500" style="width: <?= bar_width($stats['minutes'], $max_category_minutes) ?>%"></div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <section aria-labelledby="group-title" class="min-w-0 rounded-2xl border border-ink-700 bg-ink-850 p-5 md:p-6">
                    <h2 id="group-title" class="text-lg font-semibold text-white">By user group</h2>
                    <p class="mt-1 text-sm text-ink-400">Requests sent in this period, and hours used</p>

                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full min-w-[520px] text-left text-sm">
                            <thead class="text-ink-300">
                                <tr class="border-b border-ink-700">
                                    <th scope="col" class="py-2.5 pr-3 font-medium">Group</th>
                                    <th scope="col" class="px-3 py-2.5 text-right font-medium">Requests</th>
                                    <th scope="col" class="px-3 py-2.5 text-right font-medium">Approved</th>
                                    <th scope="col" class="px-3 py-2.5 text-right font-medium">Rejected</th>
                                    <th scope="col" class="px-3 py-2.5 text-right font-medium">Cancelled</th>
                                    <th scope="col" class="px-3 py-2.5 text-right font-medium whitespace-nowrap">Approval rate</th>
                                    <th scope="col" class="py-2.5 pl-3 text-right font-medium whitespace-nowrap">Hours used</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <?php foreach ($groups as $role => $stats): ?>
                                    <tr class="border-b border-ink-700 last:border-b-0">
                                        <th scope="row" class="py-3 pr-3 text-left font-semibold <?= $role_colors[$role] ?? 'text-white' ?>"><?= htmlspecialchars($role) ?>s</th>
                                        <td class="px-3 py-3 text-right text-white"><?= number_format($stats['requests']) ?></td>
                                        <td class="px-3 py-3 text-right"><?= number_format($stats['Approved']) ?></td>
                                        <td class="px-3 py-3 text-right"><?= number_format($stats['Rejected']) ?></td>
                                        <td class="px-3 py-3 text-right"><?= number_format($stats['Cancelled']) ?></td>
                                        <td class="px-3 py-3 text-right"><?= approval_rate($stats['Approved'], $stats['Rejected']) ?></td>
                                        <td class="py-3 pl-3 text-right font-semibold text-white"><?= hours_value($stats['minutes']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-4 text-xs text-ink-400">
                        Groups use each person's current role. Requests still pending are counted in the total only.
                    </p>
                </section>
            </div>

            <section aria-labelledby="equipment-title" class="mt-6 rounded-2xl border border-ink-700 bg-ink-850 p-5 md:p-6">
                <h2 id="equipment-title" class="text-lg font-semibold text-white">Equipment hours</h2>
                <p class="mt-1 text-sm text-ink-400">Hours each item was in use. All-time counts every approved booking up to now.</p>

                <div class="mt-4 overflow-x-auto">
                    <table class="w-full min-w-[760px] text-left text-sm md:text-base">
                        <thead class="text-sm text-ink-300">
                            <tr class="border-b border-ink-700">
                                <th scope="col" class="py-2.5 pr-4 font-medium">Equipment</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Category</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                                <th scope="col" class="w-[30%] px-4 py-2.5 font-medium whitespace-nowrap">Hours in period</th>
                                <th scope="col" class="px-4 py-2.5 text-right font-medium">Bookings</th>
                                <th scope="col" class="py-2.5 pl-4 text-right font-medium whitespace-nowrap">All-time hours</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$equipment_rows && !$load_error): ?>
                                <tr><td colspan="6" class="py-8 text-center text-ink-300">No equipment in the catalog yet.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($equipment_rows as $item): ?>
                                <tr class="border-b border-ink-700 last:border-b-0">
                                    <td class="py-3 pr-4">
                                        <span class="font-semibold text-white"><?= htmlspecialchars($item['name']) ?></span>
                                        <span class="block text-xs text-ink-400 md:text-sm"><?= htmlspecialchars($item['asset_tag']) ?></span>
                                    </td>
                                    <td class="px-4 py-3"><?= htmlspecialchars($item['category']) ?></td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center gap-2 font-medium whitespace-nowrap <?= $equipment_status_colors[$item['status']] ?? 'text-ink-300' ?>">
                                            <span class="size-2 rounded-full bg-current" aria-hidden="true"></span>
                                            <?= htmlspecialchars($item['status']) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-3">
                                            <span class="w-20 shrink-0 font-semibold text-white tabular-nums"><?= hours_label($item['minutes']) ?></span>
                                            <div class="h-2 min-w-0 flex-1" aria-hidden="true">
                                                <div class="h-full rounded-r bg-accent-500" style="width: <?= bar_width($item['minutes'], $max_equipment_minutes) ?>%"></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums"><?= number_format($item['bookings']) ?></td>
                                    <td class="py-3 pl-4 text-right tabular-nums"><?= hours_label((int)$item['all_minutes']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <p class="mt-6 text-sm text-ink-400">
                Hours count approved bookings only, cut to the period and to the current time. Requests are counted by the day they were sent.
            </p>

            <script>
                (function () {
                    const table = document.getElementById('heatmap');
                    const tip   = document.getElementById('heat-tip');
                    if (!table || !tip) return;

                    const value = tip.querySelector('[data-tip-value]');
                    const label = tip.querySelector('[data-tip-label]');

                    function place(e) {
                        const gap  = 14;
                        const box  = tip.getBoundingClientRect();
                        let x = e.clientX + gap;
                        let y = e.clientY + gap;
                        if (x + box.width > window.innerWidth - 8) x = e.clientX - box.width - gap;
                        if (y + box.height > window.innerHeight - 8) y = e.clientY - box.height - gap;
                        tip.style.left = Math.max(8, x) + 'px';
                        tip.style.top  = Math.max(8, y) + 'px';
                    }

                    table.addEventListener('pointerover', function (e) {
                        const cell = e.target.closest('[data-slot]');
                        if (!cell) {
                            tip.hidden = true;
                            return;
                        }
                        value.textContent = cell.dataset.value;
                        label.textContent = cell.dataset.slot + (cell.dataset.count ? ' · ' + cell.dataset.count : '');
                        tip.hidden = false;
                        place(e);
                    });

                    table.addEventListener('pointermove', function (e) {
                        if (!tip.hidden) place(e);
                    });

                    table.addEventListener('pointerleave', function () {
                        tip.hidden = true;
                    });
                })();
            </script>

        <?php endif; ?>

    </main>

</body>
</html>
