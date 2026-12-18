# Test cases

Written by the last test run (`php tools/phpunit.phar`). Run the tests again rather than editing it.
A run of only some tests lists only those.

- Run: Fri 18 Dec 2026, 15:41 +0530
- PHP 8.2.4, PHPUnit 11.5.58
- 84 cases: 84 passed, 0 failed

## Unit tests

| ID | Test case | Input | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| UT-01 | Valid new Student account | username "j_doe", email "jdoe@lab.local", password of 13 characters, role "Student" | No errors | No errors | ✅ Pass |
| UT-02 | Username left empty | username "" | Enter a username. | Enter a username. | ✅ Pass |
| UT-03 | Username shorter than 3 characters | username "ab" | Use 3–50 letters, numbers, dots, dashes or underscores. | Use 3–50 letters, numbers, dots, dashes or underscores. | ✅ Pass |
| UT-04 | Username containing a space | username "j doe" | Use 3–50 letters, numbers, dots, dashes or underscores. | Use 3–50 letters, numbers, dots, dashes or underscores. | ✅ Pass |
| UT-05 | Username of exactly 50 characters | username "a" × 50 | No error | No error | ✅ Pass |
| UT-06 | Username of 51 characters | username "a" × 51 | Use 3–50 letters, numbers, dots, dashes or underscores. | Use 3–50 letters, numbers, dots, dashes or underscores. | ✅ Pass |
| UT-07 | Email without an @ sign | email "jdoe.lab.local" | Enter a valid email address. | Enter a valid email address. | ✅ Pass |
| UT-08 | Email longer than 100 characters | email "aaaaaaaaaaaaaaaaaaaa…" (107 characters) | Enter a valid email address. | Enter a valid email address. | ✅ Pass |
| UT-09 | New account without a password | password "" | Enter a password. | Enter a password. | ✅ Pass |
| UT-10 | Edit that leaves the password empty | action "update", password "" | No error | No error | ✅ Pass |
| UT-11 | Password of 7 characters | password "abc1234" | Use at least 8 characters. | Use at least 8 characters. | ✅ Pass |
| UT-12 | Password of exactly 8 characters | password "abcd1234" | No error | No error | ✅ Pass |
| UT-13 | Password of 73 characters | password "p" × 73 | Use 72 characters or fewer. | Use 72 characters or fewer. | ✅ Pass |
| UT-14 | Role that does not exist | role "Guest" | Choose a role. | Choose a role. | ✅ Pass |
| UT-15 | Valid equipment record | name "Benchtop pH Meter", tag "LAB-0100", category "Analytical", location "Lab B - Room 204", status "Available" | No errors | No errors | ✅ Pass |
| UT-16 | Name left empty | name "" | Enter the equipment name. | Enter the equipment name. | ✅ Pass |
| UT-17 | Name of 101 characters | name "n" × 101 | Use 100 characters or fewer. | Use 100 characters or fewer. | ✅ Pass |
| UT-18 | Asset tag is trimmed and upper-cased | tag " lab-0100 " | LAB-0100 | LAB-0100 | ✅ Pass |
| UT-19 | Asset tag containing a space | asset_tag "LAB 0100" | Use up to 50 letters, numbers, dots, dashes, slashes or underscores. | Use up to 50 letters, numbers, dots, dashes, slashes or underscores. | ✅ Pass |
| UT-20 | Asset tag starting with a dash | asset_tag "-LAB0100" | Use up to 50 letters, numbers, dots, dashes, slashes or underscores. | Use up to 50 letters, numbers, dots, dashes, slashes or underscores. | ✅ Pass |
| UT-21 | Category of 51 characters | category "c" × 51 | Use 50 characters or fewer. | Use 50 characters or fewer. | ✅ Pass |
| UT-22 | Location left empty | location "" | Enter where the equipment is kept. | Enter where the equipment is kept. | ✅ Pass |
| UT-23 | Status that does not exist | status "Broken" | Choose a status. | Choose a status. | ✅ Pass |
| UT-24 | Valid new password, confirmed | new "lab-bench-2026", confirm "lab-bench-2026", username "student1" | No errors | No errors | ✅ Pass |
| UT-25 | New password left empty | new "", confirm "", username "student1" | new_password: Enter a new password. | new_password: Enter a new password. | ✅ Pass |
| UT-26 | New password of 6 characters | new "short1", confirm "short1", username "student1" | new_password: Use at least 8 characters. | new_password: Use at least 8 characters. | ✅ Pass |
| UT-27 | New password is the username in capitals | new "STUDENT1", confirm "STUDENT1", username "student1" | new_password: Your password can't be your username. | new_password: Your password can't be your username. | ✅ Pass |
| UT-28 | Confirmation does not match | new "lab-bench-2026", confirm "lab-bench-2025", username "student1" | confirm_password: The passwords don't match. | confirm_password: The passwords don't match. | ✅ Pass |
| UT-29 | Several problems at once: only the first shows | new "abc", confirm "xyz", username "student1" | new_password: Use at least 8 characters. | new_password: Use at least 8 characters. | ✅ Pass |
| UT-30 | Time sent by the calendar | "2026-12-11T10:00" | 2026-12-11 10:00:00 | 2026-12-11 10:00:00 | ✅ Pass |
| UT-31 | Time with seconds | "2026-12-11T10:00:30" | 2026-12-11 10:00:30 | 2026-12-11 10:00:30 | ✅ Pass |
| UT-32 | Date that does not exist (30 Feb) | "2026-02-30T10:00" | Refused (null) | Refused (null) | ✅ Pass |
| UT-33 | Time in a different format | "11/12/2026 10:00" | Refused (null) | Refused (null) | ✅ Pass |
| UT-34 | No time picked | nothing picked | start_time: Pick a time on the calendar. | start_time: Pick a time on the calendar. | ✅ Pass |
| UT-35 | Start time in the past | 2026-12-10T09:00 to 2026-12-10T10:00 (now 2026-12-10 12:00) | start_time: That start time has passed. Pick a new time. | start_time: That start time has passed. Pick a new time. | ✅ Pass |
| UT-36 | Start time exactly now | 2026-12-10T12:00 to 2026-12-10T13:00 (now 2026-12-10 12:00) | start_time: That start time has passed. Pick a new time. | start_time: That start time has passed. Pick a new time. | ✅ Pass |
| UT-37 | End time equal to start time | 2026-12-11T10:00 to 2026-12-11T10:00 (now 2026-12-10 12:00) | end_time: The end time must be after the start time. | end_time: The end time must be after the start time. | ✅ Pass |
| UT-38 | End time before start time | 2026-12-11T10:00 to 2026-12-11T09:00 (now 2026-12-10 12:00) | end_time: The end time must be after the start time. | end_time: The end time must be after the start time. | ✅ Pass |
| UT-39 | Valid future time range | 2026-12-11T10:00 to 2026-12-11T11:00 (now 2026-12-10 12:00) | No errors | No errors | ✅ Pass |
| UT-40 | Student books exactly 4 hours | 10:00–14:00, limit 4 hours (Students) | No errors | No errors | ✅ Pass |
| UT-41 | Student books 4 hours 15 minutes | 10:00–14:15, limit 4 hours (Students) | end_time: That is 4 hrs 15 min. Students can book up to 4 hours at a time. | end_time: That is 4 hrs 15 min. Students can book up to 4 hours at a time. | ✅ Pass |
| UT-42 | Researcher books exactly 12 hours | 08:00–20:00, limit 12 hours (Researchers) | No errors | No errors | ✅ Pass |
| UT-43 | Researcher books 13 hours | 08:00–21:00, limit 12 hours (Researchers) | end_time: That is 13 hrs. Researchers can book up to 12 hours at a time. | end_time: That is 13 hrs. Researchers can book up to 12 hours at a time. | ✅ Pass |
| UT-44 | Purpose left empty | purpose "" | purpose: Describe what you will use the equipment for. | purpose: Describe what you will use the equipment for. | ✅ Pass |
| UT-45 | Purpose of exactly 200 characters | purpose "p" × 200 | No errors | No errors | ✅ Pass |
| UT-46 | Purpose of 201 characters | purpose "p" × 201 | purpose: Keep the purpose to 200 characters or fewer. | purpose: Keep the purpose to 200 characters or fewer. | ✅ Pass |
| UT-47 | Purpose of 200 accented characters (400 bytes) | purpose "é" × 200 | No errors | No errors | ✅ Pass |
| UT-48 | Length under an hour | 45 minutes | 45 min | 45 min | ✅ Pass |
| UT-49 | Length of exactly 1 hour | 60 minutes | 1 hr | 1 hr | ✅ Pass |
| UT-50 | Length in hours and minutes | 135 minutes | 2 hrs 15 min | 2 hrs 15 min | ✅ Pass |
| UT-51 | Reason left empty | reason "" | reason: Give a reason. The requester will see it. | reason: Give a reason. The requester will see it. | ✅ Pass |
| UT-52 | Reason of exactly 500 characters | reason "r" × 500 | No errors | No errors | ✅ Pass |
| UT-53 | Reason of 501 characters | reason "r" × 501 | reason: Keep the reason to 500 characters or fewer. | reason: Keep the reason to 500 characters or fewer. | ✅ Pass |

## Integration tests

| ID | Test case | Input | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| IT-01 | Sign in with correct details | student1, correct password, role Student | sent to: dashboard.php | sent to: dashboard.php | ✅ Pass |
| IT-02 | Sign in with a wrong password | student1, wrong password, role Student | sent to: index.php<br>message: Incorrect username or email, password, or role. | sent to: index.php<br>message: Incorrect username or email, password, or role. | ✅ Pass |
| IT-03 | Sign in with the right password but the wrong role | student1, correct password, role Researcher | sent to: index.php<br>message: Incorrect username or email, password, or role. | sent to: index.php<br>message: Incorrect username or email, password, or role. | ✅ Pass |
| IT-04 | Sign in to a deactivated account | student1 (deactivated), correct password, role Student | sent to: index.php<br>message: This account has been deactivated. Ask your lab administrator to turn it back on. | sent to: index.php<br>message: This account has been deactivated. Ask your lab administrator to turn it back on. | ✅ Pass |
| IT-05 | A temporary password must be changed before anything else | admin with a temporary password signs in, then opens admin_dashboard.php | after signing in, sent to: change_password.php<br>admin_dashboard.php sends to: change_password.php | after signing in, sent to: change_password.php<br>admin_dashboard.php sends to: change_password.php | ✅ Pass |
| IT-06 | Changing the temporary password | admin sets new password "lab-bench-2026", confirmed | sent to: admin_dashboard.php<br>must_change_password: 0<br>new password works: yes | sent to: admin_dashboard.php<br>must_change_password: 0<br>new password works: yes | ✅ Pass |
| IT-07 | A signed-out visitor is sent to the sign-in page | signed out, opens dashboard.php | sent to: index.php | sent to: index.php | ✅ Pass |
| IT-08 | The availability API refuses a signed-out visitor | signed out, GET availability.php for the Confocal Microscope | HTTP status: 401<br>error: Sign in to check availability. | HTTP status: 401<br>error: Sign in to check availability. | ✅ Pass |
| IT-09 | Student books a free time slot | student1 books the Confocal Microscope, Sat 19 Dec, 10:00–11:00 | message: Request sent: Confocal Microscope, Sat 19 Dec, 10:00–11:00. The lab admin will review it.<br>saved with status: Pending | message: Request sent: Confocal Microscope, Sat 19 Dec, 10:00–11:00. The lab admin will review it.<br>saved with status: Pending | ✅ Pass |
| IT-10 | Student books longer than the 4-hour limit | student1 books 5 hours, 10:00–15:00 tomorrow | error: That is 5 hrs. Students can book up to 4 hours at a time.<br>requests saved: 0 | error: That is 5 hrs. Students can book up to 4 hours at a time.<br>requests saved: 0 | ✅ Pass |
| IT-11 | Booking a time that overlaps an approved booking | researcher1 has 10:00–11:00 approved; student1 books 10:30–11:30 | error: This time clashes with an approved booking (Sat 19 Dec, 10:00–11:00). Pick another time.<br>requests saved: 0 | error: This time clashes with an approved booking (Sat 19 Dec, 10:00–11:00). Pick another time.<br>requests saved: 0 | ✅ Pass |
| IT-12 | Booking that starts exactly when an approved one ends | researcher1 has 10:00–11:00 approved; student1 books 11:00–12:00 | message: Request sent: Confocal Microscope, Sat 19 Dec, 11:00–12:00. The lab admin will review it.<br>requests saved: 1 | message: Request sent: Confocal Microscope, Sat 19 Dec, 11:00–12:00. The lab admin will review it.<br>requests saved: 1 | ✅ Pass |
| IT-13 | Booking equipment that is under maintenance | student1 books the UV-Vis Spectrophotometer (Maintenance), 10:00–11:00 tomorrow | error: This equipment is under maintenance and can't be booked right now.<br>requests saved: 0 | error: This equipment is under maintenance and can't be booked right now.<br>requests saved: 0 | ✅ Pass |
| IT-14 | Booking form sent with a forged CSRF token | student1 posts a valid booking with csrf_token "forged-token" | message: Your session expired. Reload the page and try again.<br>requests saved: 0 | message: Your session expired. Reload the page and try again.<br>requests saved: 0 | ✅ Pass |
| IT-15 | Student cancels their own pending request | student1 cancels R-004 (their own, Pending, tomorrow) | message: Cancelled R-004: Confocal Microscope, Sat 19 Dec, 10:00–11:00.<br>status: Cancelled<br>cancelled_at recorded: yes | message: Cancelled R-004: Confocal Microscope, Sat 19 Dec, 10:00–11:00.<br>status: Cancelled<br>cancelled_at recorded: yes | ✅ Pass |
| IT-16 | Student tries to cancel someone else's request | student1 cancels R-004, which is researcher1's | message: That request doesn't exist.<br>status: Pending | message: That request doesn't exist.<br>status: Pending | ✅ Pass |
| IT-17 | Admin approves a pending request | admin approves student1's R-004; researcher1 has an overlapping pending request | message: Approved R-004: Confocal Microscope for student1, Sat 19 Dec, 10:00–11:00. 1 other pending request for that time now clashes. Reject it with a reason.<br>status: Approved<br>reviewed by: 1 | message: Approved R-004: Confocal Microscope for student1, Sat 19 Dec, 10:00–11:00. 1 other pending request for that time now clashes. Reject it with a reason.<br>status: Approved<br>reviewed by: 1 | ✅ Pass |
| IT-18 | Admin tries to approve a request that clashes with an approved one | admin approves R-005 (10:30–11:30), which overlaps approved R-004 (10:00–11:00) | message: R-005 can't be approved because it clashes with approved request R-004 (Sat 19 Dec, 10:00–11:00). Reject it instead.<br>status: Pending | message: R-005 can't be approved because it clashes with approved request R-004 (Sat 19 Dec, 10:00–11:00). Reject it instead.<br>status: Pending | ✅ Pass |
| IT-19 | Admin rejects a request without giving a reason | admin rejects R-004 with a reason of only spaces | error: Give a reason. The requester will see it.<br>status: Pending | error: Give a reason. The requester will see it.<br>status: Pending | ✅ Pass |
| IT-20 | Admin rejects a request with a reason | admin rejects R-004 with reason "The microscope is being recalibrated that morning." | message: Rejected R-004: Confocal Microscope for student1, Sat 19 Dec, 10:00–11:00. The requester will see your reason.<br>status: Rejected<br>reason saved: The microscope is being recalibrated that morning. | message: Rejected R-004: Confocal Microscope for student1, Sat 19 Dec, 10:00–11:00. The requester will see your reason.<br>status: Rejected<br>reason saved: The microscope is being recalibrated that morning. | ✅ Pass |
| IT-21 | A student cannot use the approval handler | student1 posts "approve" for their own R-004 to process_approval.php | sent to: index.php<br>status: Pending | sent to: index.php<br>status: Pending | ✅ Pass |
| IT-22 | Admin creates a user account | username "new_student", email "new.student@lab.local", password "temporary-pass", role Student | message: Added new_student as U-004. Give them the temporary password. They'll choose their own when they first sign in.<br>role: Student<br>status: Active<br>max_booking_hours: 4<br>must_change_password: 1 | message: Added new_student as U-004. Give them the temporary password. They'll choose their own when they first sign in.<br>role: Student<br>status: Active<br>max_booking_hours: 4<br>must_change_password: 1 | ✅ Pass |
| IT-23 | Admin creates a user with a username that is taken | username "student1" (taken), email "someone.else@lab.local" | error: That username is already taken.<br>accounts: 3 | error: That username is already taken.<br>accounts: 3 | ✅ Pass |
| IT-24 | Admin creates a user with an email that is taken, in capitals | username "another_user", email "STUDENT1@LAB.LOCAL" (student1@lab.local is taken) | error: Another account already uses this email.<br>accounts: 3 | error: Another account already uses this email.<br>accounts: 3 | ✅ Pass |
| IT-25 | Admin changes a user's role | student1: role Student → Researcher, password left empty | message: Saved changes to student1.<br>role: Researcher<br>max_booking_hours: 12 | message: Saved changes to student1.<br>role: Researcher<br>max_booking_hours: 12 | ✅ Pass |
| IT-26 | Admin deactivates a user who is signed in | admin deactivates student1, then student1's open session loads dashboard.php | message: Deactivated student1. They can no longer sign in.<br>status: Inactive<br>student1's next page sends to: index.php | message: Deactivated student1. They can no longer sign in.<br>status: Inactive<br>student1's next page sends to: index.php | ✅ Pass |
| IT-27 | Admin tries to deactivate their own account | admin deactivates admin (themself) | message: You can't change the status of your own account.<br>status: Active | message: You can't change the status of your own account.<br>status: Active | ✅ Pass |
| IT-28 | Admin adds equipment, with the asset tag typed in lower case | name "Benchtop pH Meter", tag " lab-0100 ", category "Analytical", location "Lab B - Room 204" | message: Added Benchtop pH Meter (LAB-0100).<br>saved tag: LAB-0100<br>status: Available | message: Added Benchtop pH Meter (LAB-0100).<br>saved tag: LAB-0100<br>status: Available | ✅ Pass |
| IT-29 | Admin adds equipment with an asset tag that is taken | name "Second Microscope", tag "lab-0001" (LAB-0001 is the Confocal Microscope) | error: That tag is already used by Confocal Microscope.<br>equipment items: 5 | error: That tag is already used by Confocal Microscope.<br>equipment items: 5 | ✅ Pass |
| IT-30 | Admin sets equipment with an upcoming booking to Maintenance | Confocal Microscope: status Available → Maintenance; student1 has it approved tomorrow | message: Saved changes to Confocal Microscope. It's now Maintenance. 1 upcoming booking was not cancelled. If it's pending, you can reject it in the approval queue. If it's approved, only its requester can cancel it, before it starts.<br>equipment: Maintenance<br>booking status: Approved | message: Saved changes to Confocal Microscope. It's now Maintenance. 1 upcoming booking was not cancelled. If it's pending, you can reject it in the approval queue. If it's approved, only its requester can cancel it, before it starts.<br>equipment: Maintenance<br>booking status: Approved | ✅ Pass |
| IT-31 | The availability API refuses a date that does not exist | student1, GET availability.php with from=2026-12-32 | HTTP status: 400<br>error: Give equipment_id, and from/to dates (YYYY-MM-DD) up to 14 days apart. | HTTP status: 400<br>error: Give equipment_id, and from/to dates (YYYY-MM-DD) up to 14 days apart. | ✅ Pass |
