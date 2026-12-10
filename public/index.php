<?php

    require __DIR__ . '/../src/auth/session.php';
    start_session();

    if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === TRUE) {
        header('Location: ' . (($_SESSION['role'] ?? '') === 'Admin' ? 'admin_dashboard.php' : 'dashboard.php'));
        exit;
    }

    $error = $_SESSION['login_error'] ?? null;
    $old   = $_SESSION['login_old'] ?? [];
    unset($_SESSION['login_error'], $_SESSION['login_old']);

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $roles = [
        'Student'    => ['label' => 'Student',       'hint' => 'Book equipment for up to 4 hours per booking.'],
        'Researcher' => ['label' => 'Researcher',    'hint' => 'Book equipment for up to 12 hours per booking.'],
        'Admin'      => ['label' => 'Administrator', 'hint' => 'Manage equipment, users and reservation approvals.'],
    ];

    $identifier    = $old['identifier'] ?? '';
    $selected_role = isset($roles[$old['role'] ?? '']) ? $old['role'] : 'Student';
    $invalid       = $old['invalid'] ?? [];

    if ($invalid) {
        $focus = $invalid[0];
    } else {
        $focus = $identifier === '' ? 'identifier' : 'password';
    }

    function invalid_attr($field, $invalid) {
        return in_array($field, $invalid, true) ? 'aria-invalid="true"' : '';
    }

?>
<!DOCTYPE html>
<html lang="en" class="scheme-dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in - Laboratory Reservation System</title>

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
                <h1 class="text-2xl font-semibold tracking-tight text-white">Sign in</h1>
                <p class="mt-2 text-sm text-ink-300">Use the account your lab admin gave you.</p>
            </div>

            <form id="login-form" action="process_login.php" method="POST" class="space-y-5 px-5 pt-6 pb-7 sm:px-7" novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                <p id="login-alert" role="alert"
                   class="rounded-lg border border-danger-800 bg-danger-950 px-3 py-2.5 text-sm text-danger-400"
                   <?php echo $error ? '' : 'hidden'; ?>><?php echo htmlspecialchars($error ?? ''); ?></p>

                <div>
                    <label for="identifier" class="mb-2 block text-sm font-medium text-ink-100">Username or email</label>
                    <input type="text" id="identifier" name="identifier"
                           class="block w-full rounded-lg border border-ink-700 bg-ink-800 px-3 py-2.5 text-sm text-white transition
                                  hover:border-ink-600
                                  focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none
                                  aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"
                           value="<?php echo htmlspecialchars($identifier); ?>"
                           autocomplete="username" required
                           <?php echo invalid_attr('identifier', $invalid); ?>
                           <?php echo $focus === 'identifier' ? 'autofocus' : ''; ?>>
                </div>

                <div>
                    <div class="mb-2 flex items-center justify-between">
                        <label for="password" class="block text-sm font-medium text-ink-100">Password</label>
                        <button type="button" id="forgot-password"
                                class="cursor-pointer text-xs font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline"
                                aria-controls="forgot-note" aria-expanded="false">Forgot password?</button>
                    </div>
                    <div class="relative">
                        <input type="password" id="password" name="password"
                               class="block w-full rounded-lg border border-ink-700 bg-ink-800 py-2.5 pr-16 pl-3 text-sm text-white transition
                                      hover:border-ink-600
                                      focus:border-accent-500 focus:ring-2 focus:ring-accent-500/30 focus:outline-none
                                      aria-[invalid=true]:border-danger-400 aria-[invalid=true]:focus:ring-danger-400/30"
                               autocomplete="current-password" required
                               <?php echo invalid_attr('password', $invalid); ?>
                               <?php echo $focus === 'password' ? 'autofocus' : ''; ?>>
                        <button type="button" id="toggle-password"
                                class="absolute inset-y-0 right-0 cursor-pointer px-3 text-xs font-semibold text-accent-400 transition hover:text-accent-300 focus:outline-none focus-visible:underline"
                                aria-label="Show password">Show</button>
                    </div>
                    <p id="forgot-note" class="mt-2 text-xs text-ink-300" hidden>
                        Passwords are reset by your lab administrator. Ask them to set a new one for you.
                    </p>
                </div>

                <fieldset class="min-w-0">
                    <legend class="mb-2 block text-sm font-medium text-ink-100">Role access level</legend>
                    <div class="flex gap-1 rounded-lg border border-ink-700 bg-ink-850 p-1">
                        <?php foreach ($roles as $value => $role): ?>
                            <label class="min-w-0 flex-auto cursor-pointer truncate rounded-md border border-transparent px-1.5 py-2 text-center text-[13px] font-medium text-ink-300 transition
                                          max-[359px]:px-1 max-[359px]:text-xs sm:flex-1 sm:px-2 sm:text-sm
                                          hover:text-ink-100
                                          has-[:checked]:border-ink-700 has-[:checked]:bg-ink-950 has-[:checked]:text-accent-400
                                          has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-accent-500/40">
                                <input type="radio" name="role" class="sr-only"
                                       value="<?php echo $value; ?>"
                                       data-hint="<?php echo htmlspecialchars($role['hint']); ?>"
                                       <?php echo $value === $selected_role ? 'checked' : ''; ?>>
                                <?php echo $role['label']; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p id="role-hint" class="mt-2 text-xs text-ink-400"><?php echo htmlspecialchars($roles[$selected_role]['hint']); ?></p>
                </fieldset>

                <button type="submit"
                        class="flex w-full cursor-pointer items-center justify-center rounded-lg bg-accent-500 px-4 py-2.5 text-sm font-semibold text-ink-950 transition
                               hover:bg-accent-400
                               focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-400 focus-visible:ring-offset-2 focus-visible:ring-offset-ink-950">
                    Sign in
                </button>

                <p class="text-xs leading-5 text-ink-400">
                    Accounts are created by your lab administrator. There is no self sign-up.
                    If you don't have one, ask the admin to add you.
                </p>
            </form>
        </div>
    </main>

    <script>
        (function () {
            const form       = document.getElementById('login-form');
            const identifier = document.getElementById('identifier');
            const password   = document.getElementById('password');
            const alertBox   = document.getElementById('login-alert');
            const toggle     = document.getElementById('toggle-password');
            const forgot     = document.getElementById('forgot-password');
            const forgotNote = document.getElementById('forgot-note');
            const roleHint   = document.getElementById('role-hint');

            toggle.addEventListener('click', function () {
                const show = password.type === 'password';
                password.type = show ? 'text' : 'password';
                toggle.textContent = show ? 'Hide' : 'Show';
                toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });

            forgot.addEventListener('click', function () {
                forgotNote.hidden = !forgotNote.hidden;
                forgot.setAttribute('aria-expanded', String(!forgotNote.hidden));
            });

            form.querySelectorAll('input[name="role"]').forEach(function (radio) {
                radio.addEventListener('change', function () {
                    roleHint.textContent = radio.dataset.hint;
                });
            });

            [identifier, password].forEach(function (field) {
                field.addEventListener('input', function () {
                    field.removeAttribute('aria-invalid');
                });
            });

            form.addEventListener('submit', function (e) {
                const empty = [];
                if (identifier.value.trim() === '') empty.push(identifier);
                if (password.value === '') empty.push(password);
                if (empty.length === 0) return;

                e.preventDefault();
                [identifier, password].forEach(function (field) {
                    if (empty.includes(field)) field.setAttribute('aria-invalid', 'true');
                    else field.removeAttribute('aria-invalid');
                });
                alertBox.textContent = 'Enter your username or email and your password.';
                alertBox.hidden = false;
                empty[0].focus();
            });
        })();
    </script>
</body>
</html>
