<?php

    // Input rules shared by the handlers in src/controllers/ and covered by tests/Unit/.
    //
    // Every function here is pure: it takes plain values and returns error messages keyed by form field,
    // and an empty array means the input is valid. Nothing here reads the database or the session, so the
    // rules can be tested on their own. Checks that need the database (unique usernames, emails and asset
    // tags, overlapping bookings, equipment status) stay in the handlers.
    //
    // The views' inline JS repeats these rules with the same messages, so change both together.

    const ROLE_BOOKING_HOURS = [
        'Student'    => 4,
        'Researcher' => 12,
        'Admin'      => 0,
    ];

    const EQUIPMENT_STATUSES = ['Available', 'Maintenance', 'Decommissioned'];

    const PASSWORD_MIN_LENGTH = 8;   // characters
    const PASSWORD_MAX_BYTES  = 72;  // bcrypt ignores anything past 72 bytes
    const PURPOSE_MAX_LENGTH  = 200;
    const REASON_MAX_LENGTH   = 500;

    // ---- User accounts (process_user.php) ------------------------------------------------------------

    // $action is 'create' or 'update'. On update an empty password means "keep the current one".
    function validate_user_fields($action, $username, $email, $password, $role) {
        $errors = [];

        if ($username === '') {
            $errors['username'] = 'Enter a username.';
        } elseif (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            $errors['username'] = 'Use 3–50 letters, numbers, dots, dashes or underscores.';
        }

        if ($email === '') {
            $errors['email'] = 'Enter an email address.';
        } elseif (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if ($action === 'create' && $password === '') {
            $errors['password'] = 'Enter a password.';
        } elseif ($password !== '' && mb_strlen($password) < PASSWORD_MIN_LENGTH) {
            $errors['password'] = 'Use at least ' . PASSWORD_MIN_LENGTH . ' characters.';
        } elseif (strlen($password) > PASSWORD_MAX_BYTES) {
            $errors['password'] = 'Use ' . PASSWORD_MAX_BYTES . ' characters or fewer.';
        }

        if (!isset(ROLE_BOOKING_HOURS[$role])) {
            $errors['role'] = 'Choose a role.';
        }

        return $errors;
    }

    // ---- Own password change (process_change_password.php) -------------------------------------------

    // Returns at most one error: the first rule that fails, in this order.
    function validate_new_password($new, $confirm, $username) {
        if ($new === '') {
            return ['new_password' => 'Enter a new password.'];
        }
        if (mb_strlen($new) < PASSWORD_MIN_LENGTH) {
            return ['new_password' => 'Use at least ' . PASSWORD_MIN_LENGTH . ' characters.'];
        }
        if (strlen($new) > PASSWORD_MAX_BYTES) {
            return ['new_password' => 'Use ' . PASSWORD_MAX_BYTES . ' characters or fewer.'];
        }
        if (strcasecmp($new, $username) === 0) {
            return ['new_password' => "Your password can't be your username."];
        }
        if ($confirm !== $new) {
            return ['confirm_password' => "The passwords don't match."];
        }
        return [];
    }

    // ---- Equipment records (process_equipment.php) ---------------------------------------------------

    // Asset tags are stored trimmed and upper-case, so "lab-0001 " and "LAB-0001" are the same tag.
    function normalize_asset_tag($asset_tag) {
        return strtoupper(trim($asset_tag));
    }

    // $asset_tag must already be normalized with normalize_asset_tag().
    function validate_equipment_fields($name, $asset_tag, $category, $location, $status) {
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Enter the equipment name.';
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = 'Use 100 characters or fewer.';
        }

        if ($asset_tag === '') {
            $errors['asset_tag'] = 'Enter the asset tag.';
        } elseif (!preg_match('/^[A-Z0-9][A-Z0-9.\/_-]{0,49}$/', $asset_tag)) {
            $errors['asset_tag'] = 'Use up to 50 letters, numbers, dots, dashes, slashes or underscores.';
        }

        if ($category === '') {
            $errors['category'] = 'Enter a category.';
        } elseif (mb_strlen($category) > 50) {
            $errors['category'] = 'Use 50 characters or fewer.';
        }

        if ($location === '') {
            $errors['location'] = 'Enter where the equipment is kept.';
        } elseif (mb_strlen($location) > 100) {
            $errors['location'] = 'Use 100 characters or fewer.';
        }

        if (!in_array($status, EQUIPMENT_STATUSES, true)) {
            $errors['status'] = 'Choose a status.';
        }

        return $errors;
    }

    // ---- Booking requests (process_booking.php) ------------------------------------------------------

    // Reads a time from the booking form (Y-m-d\TH:i, seconds optional) in the app's timezone.
    // Returns null unless the whole value is a real date and time, so "2026-02-30T10:00" is refused
    // instead of rolling over to 2 March.
    function parse_local_datetime($value) {
        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
            $date   = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date;
            }
        }
        return null;
    }

    // $start and $end come from parse_local_datetime(), so either may be null. Times are picked on the
    // calendar, so a missing or malformed one means nothing was picked.
    function validate_booking_times($start, $end, DateTimeImmutable $now) {
        if (!$start || !$end) {
            return ['start_time' => 'Pick a time on the calendar.'];
        }
        if ($start <= $now) {
            return ['start_time' => 'That start time has passed. Pick a new time.'];
        }
        if ($end <= $start) {
            return ['end_time' => 'The end time must be after the start time.'];
        }
        return [];
    }

    // The role's longest allowed booking, from users.max_booking_hours. Call it only after
    // validate_booking_times() has passed. $role_plural is "Students" or "Researchers".
    function validate_booking_length(DateTimeImmutable $start, DateTimeImmutable $end, $max_hours, $role_plural) {
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes > $max_hours * 60) {
            return ['end_time' => sprintf(
                'That is %s. %s can book up to %d hours at a time.',
                describe_minutes($minutes), $role_plural, $max_hours
            )];
        }
        return [];
    }

    function validate_booking_purpose($purpose) {
        if ($purpose === '') {
            return ['purpose' => 'Describe what you will use the equipment for.'];
        }
        if (mb_strlen($purpose) > PURPOSE_MAX_LENGTH) {
            return ['purpose' => 'Keep the purpose to ' . PURPOSE_MAX_LENGTH . ' characters or fewer.'];
        }
        return [];
    }

    // "45 min", "1 hr", "2 hrs 15 min".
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

    // ---- Approval queue (process_approval.php) -------------------------------------------------------

    function validate_rejection_reason($reason) {
        if ($reason === '') {
            return ['reason' => 'Give a reason. The requester will see it.'];
        }
        if (mb_strlen($reason) > REASON_MAX_LENGTH) {
            return ['reason' => 'Keep the reason to ' . REASON_MAX_LENGTH . ' characters or fewer.'];
        }
        return [];
    }
