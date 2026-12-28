# clinic
git init
git add .
git commit -m "Initial commit"
git branch -M main
git remote add origin https://github.com/Rommelpalermo/clinic.git
git push -u origin main

## MySQL setup

Start Apache and MySQL in XAMPP. Import `database.sql` into MySQL with phpMyAdmin, or run this from Command Prompt:

```bat
C:\xampp\mysql\bin\mysql.exe -u root < C:\xampp\htdocs\clinic\database.sql
```

The PHP API in `api.php` reads and writes the `clinic` database through PDO. `db.php` defaults to XAMPP's local `root` account with a blank password. Override the connection with `CLINIC_DB_HOST`, `CLINIC_DB_NAME`, `CLINIC_DB_USER`, and `CLINIC_DB_PASSWORD` environment variables when needed.

## Accounts & roles

Open `http://localhost/CLINIC/clinic/login.html` to create the first admin account (username + password between 12 and 72 characters). Once an admin exists, the page supports:
- **Admin & Staff sign-in**: Admins manage patients, visits, appointments, notifications, inventory, analytics, and user accounts (`admin`, `staff`, `patient`). Staff accounts have clinical access without user administration.
- **Student / Patient sign-up & portal**: Registered students can create a portal login using their Student ID (or admins can create accounts for them) to book/reschedule/cancel appointments, view visit history, and receive follow-up check-up notifications.

When recording a visit, add medication requests from inventory items in the `Medication` category. The requested quantities are deducted atomically with the visit; requests exceeding available stock are rejected without recording the visit. Setting a visit's status to `Follow-up Needed` allows scheduling a follow-up check-up appointment immediately or generating follow-up alerts.

## Appointments & follow-up check-up notifications

- **Appointments**: Staff and patients can schedule, confirm, reschedule, complete, or cancel appointments (including Follow-up Check-up, General Check-up, Consultation, and Medical Clearance).
- **In-app follow-up notifications**: Automatically generated for visits needing follow-up, upcoming follow-up check-ups (within 3 days), overdue follow-up check-ups, and appointment updates. Both clinic staff and logged-in students see live unread badges and a notification bell/center with mark-as-read controls. Staff can also send custom in-app follow-up check-up notices without needing an SMTP server.
- **Optional email notifications**: Staff can still send email reminders from the Dashboard, Patients, Appointments, or Notifications pages. Patient email addresses must be saved on the patient record. Email delivery uses PHP's `mail()` function, so set a valid `CLINIC_MAIL_FROM` environment variable and configure an SMTP relay for PHP before sending. On XAMPP, set the SMTP server and sender in `C:\xampp\php\php.ini` under `[mail function]`, then restart Apache. PHP's `mail()` confirms that the server accepted a message; it cannot confirm inbox delivery.
