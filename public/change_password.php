<?php

    require __DIR__ . '/../src/auth/session.php';
    require __DIR__ . '/../config/db.php';
    start_session();

    if (($_SESSION['loggedin'] ?? false) !== TRUE) {
        $_SESSION['login_error'] = 'Please sign in to continue.';
        header('Location: index.php');
        exit;
    }

    if (empty($_SESSION['must_change_password'])) {
        header('Location: ' . (($_SESSION['role'] ?? '') === 'Admin' ? 'admin_dashboard.php' : 'dashboard.php'));
        exit;
    }

    try {
        $pdo  = open_db_connection();
        $stmt = $pdo->prepare('SELECT password_version FROM users WHERE user_id = ?');
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $me = $stmt->fetch();
        close_db_connection($pdo);
        require_current_password($me);
    } catch (\PDOException $e) {
        // The form still renders; process_change_password.php repeats the check on submit.
        error_log('Change password page DB error: ' . $e->getMessage());
    }

    $error   = $_SESSION['password_error'] ?? null;
    $invalid = $_SESSION['password_invalid'] ?? [];
    unset($_SESSION['password_error'], $_SESSION['password_invalid']);

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $focus = $invalid[0] ?? 'new_password';

    function invalid_attr($field, $invalid) {
        return in_array($field, $invalid, true) ? 'aria-invalid="true"' : '';
    }

?>
<!DOCTYPE html>
<html lang="en" class="scheme-dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a new password - Laboratory Reservation System</title>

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

            --color-danger-400: #ec7a70;
            --color-danger-800: #6e2f2f;
            --color-danger-950: #2a1719;
        }

        @utility bg-lab-grid {
            background-image:
                linear-gradient(to right, rgb(255 255 255 / 0.035) 1px, transparent 1px),
                linear-gradient(to bottom, rgb(255 255 255 / 0.035) 1px, transparent 1px);
            background-size: 24px 24px;
        }

        @layer base {
            input:-webkit-autofill,
            input:-webkit-autofill:hover,
            input:-webkit-autofill:focus {
                -webkit-text-fill-color: #fff;
                caret-color: #fff;
                box-shadow: 0 0 0 1000px var(--color-ink-800) inset;
                transition: background-color 9999s ease-out;
            }
        }
    </style>
</head>
<body class="bg-lab-grid min-h-screen bg-ink-950 text-ink-100 antialiased">

    <header class="border-b border-ink-700 bg-ink-900">
        <div class="flex h-14 items-center justify-center gap-3 px-4">
            <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-accent-500 text-ink-950" aria-hidden="true">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 3h6"/><path d="M10 3v6.2L4.8 18.6A1.6 1.6 0 0 0 6.2 21h11.6a1.6 1.6 0 0 0 1.4-2.4L14 9.2V3"/><path d="M7.5 15h9"/>
                </svg>
            </span>
            <span class="text-base font-semibold tracking-tight text-white sm:text-lg">Laboratory Reservation System</span>
        </div>
    </header>

    <main class="flex justify-center px-4 py-10">
        <div class="w-full max-w-md rounded-2xl border border-ink-700 bg-ink-850 shadow-xl shadow-black/30">

            <div class="border-b border-ink-700 px-5 pt-7 pb-6 text-center sm:px-7">
                <h1 class="text-2xl font-semibold tracking-tight text-white">Choose a new password</h1>
                <p class="mt-2 text-sm text-ink-300">
                    You're signed in as <span class="font-semibold text-white"><?php echo htmlspecialchars($_SESSION['username'] ?? ''); ?></span>
                    with a temporary password. Set your own to continue.
                </p>
            </div>

            <form id="password-form" action="process_change_password.php" method="POST" class="space-y-5 px-5 pt-6 pb-7 sm:px-7" novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                <p id="password-alert" role="alert"
                   class="rounded-lg border border-danger-800 bg-danger-950 px-3 py-2.5 text-sm text-danger-400"
                   <?php echo $error ? '' : 'hidden'; ?>><?php echo htmlspecialchars($error ?? ''); ?></p>

                <div>
                    <label for="new_password" class="mb-2 block text-sm font-medium text-ink-100">New password</label>
                    <div class="relative">
                        <input type="password" id="new_password" name="new_password"
                               class="block w-full rounded-lg border border-ink-700 bg-ink-800 py-2.5 pr-16 pl-3 text-sm text-white transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none
                                      aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"
                               autocomplete="new-password" aria-describedby="new-password-hint" required
                               <?php echo invalid_attr('new_password', $invalid); ?>
                               <?php echo $focus === 'new_password' ? 'autofocus' : ''; ?>>
                        <button type="button" data-toggle-password="new_password"
                                class="absolute inset-y-0 right-0 cursor-pointer px-3 text-xs font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline"
                                aria-label="Show password">Show</button>
                    </div>
                    <p id="new-password-hint" class="mt-2 text-xs text-ink-400">At least 8 characters, and not your username.</p>
                </div>

                <div>
                    <label for="confirm_password" class="mb-2 block text-sm font-medium text-ink-100">Confirm new password</label>
                    <div class="relative">
                        <input type="password" id="confirm_password" name="confirm_password"
                               class="block w-full rounded-lg border border-ink-700 bg-ink-800 py-2.5 pr-16 pl-3 text-sm text-white transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none
                                      aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"
                               autocomplete="new-password" required
                               <?php echo invalid_attr('confirm_password', $invalid); ?>
                               <?php echo $focus === 'confirm_password' ? 'autofocus' : ''; ?>>
                        <button type="button" data-toggle-password="confirm_password"
                                class="absolute inset-y-0 right-0 cursor-pointer px-3 text-xs font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline"
                                aria-label="Show password">Show</button>
                    </div>
                </div>

                <button type="submit"
                        class="flex w-full cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-4 py-2.5 text-sm font-semibold text-ink-950 transition
                               hover:bg-accent-400
                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-950">
                    Save new password
                </button>

                <p class="text-center text-xs text-ink-400">
                    Not you?
                    <a href="logout.php" class="font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline">Sign out</a>
                </p>
            </form>
        </div>
    </main>

    <script>
        (function () {
            const form     = document.getElementById('password-form');
            const password = document.getElementById('new_password');
            const confirm  = document.getElementById('confirm_password');
            const alertBox = document.getElementById('password-alert');
            const username = <?php echo json_encode($_SESSION['username'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

            document.querySelectorAll('[data-toggle-password]').forEach(function (toggle) {
                const input = document.getElementById(toggle.dataset.togglePassword);
                toggle.addEventListener('click', function () {
                    const show = input.type === 'password';
                    input.type = show ? 'text' : 'password';
                    toggle.textContent = show ? 'Hide' : 'Show';
                    toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                });
            });

            [password, confirm].forEach(function (field) {
                field.addEventListener('input', function () {
                    field.removeAttribute('aria-invalid');
                });
            });

            function fail(field, message) {
                [password, confirm].forEach(function (f) {
                    if (f === field) f.setAttribute('aria-invalid', 'true');
                    else f.removeAttribute('aria-invalid');
                });
                alertBox.textContent = message;
                alertBox.hidden = false;
                field.focus();
            }

            form.addEventListener('submit', function (e) {
                let field = null, message = '';

                if (password.value === '') {
                    field = password; message = 'Enter a new password.';
                } else if (password.value.length < 8) {
                    field = password; message = 'Use at least 8 characters.';
                } else if (password.value.toLowerCase() === username.toLowerCase()) {
                    field = password; message = "Your password can't be your username.";
                } else if (confirm.value !== password.value) {
                    field = confirm; message = "The passwords don't match.";
                }

                if (field) {
                    e.preventDefault();
                    fail(field, message);
                }
            });
        })();
    </script>
</body>
</html>
