
<?php
session_start();

/* ================= DATABASE CONNECTION ================= */

$host = "localhost";
$dbname = "hospital_db";
$username = "root";
$password = "";

try {
    $conn = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    die("Database connection failed. Check XAMPP and database settings.");
}

/* ================= SMTP CONFIGURATION ================= */

// Install PHPMailer using Composer.
// Change these values to your own SMTP details.

define("SMTP_HOST", "smtp.gmail.com");
define("SMTP_USER", "your-email@gmail.com");
define("SMTP_PASS", "your-16-character-app-password");
define("SMTP_PORT", 587);

function sendMail($to, $subject, $message) {

    $autoload = __DIR__ . "/vendor/autoload.php";

    if (!file_exists($autoload)) {
        return false;
    }

    require_once $autoload;

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure =
            PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;

        $mail->setFrom(SMTP_USER, "City Hospital");
        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $message;

        $mail->send();
        return true;

    } catch (Exception $e) {
        error_log("Email error: " . $e->getMessage());
        return false;
    }
}

/* ================= HELPER FUNCTIONS ================= */

function response($success, $message, $data = []) {
    header("Content-Type: application/json");
    echo json_encode(array_merge([
        "success" => $success,
        "message" => $message
    ], $data));
    exit;
}

function clean($value) {
    return trim((string)$value);
}

function requireRole($role) {
    if (
        !isset($_SESSION['user_id']) ||
        $_SESSION['role'] !== $role
    ) {
        response(false, "Unauthorized access.");
    }
}

function csrfCheck() {
    if (
        !isset($_POST['csrf']) ||
        !hash_equals($_SESSION['csrf'], $_POST['csrf'])
    ) {
        response(false, "Invalid request. Refresh the page.");
    }
}

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ================= AJAX BACKEND ================= */

if (isset($_POST['action'])) {

    csrfCheck();

    $action = $_POST['action'];

    /* REGISTER */

    if ($action == "register") {

        $name = clean($_POST['name'] ?? '');
        $email = filter_var(
            $_POST['email'] ?? '',
            FILTER_VALIDATE_EMAIL
        );
        $pass = $_POST['password'] ?? '';
        $role = $_POST['role'] ?? '';
        $specialty = clean($_POST['specialty'] ?? '');
        $signature = clean($_POST['signature'] ?? '');

        if (!$name || !$email || strlen($pass) < 8) {
            response(false, "Enter valid details. Password must be at least 8 characters.");
        }

        if (!in_array($role, ['patient', 'doctor'], true)) {
            response(false, "Invalid account type.");
        }

        if ($role == "doctor" && !$specialty) {
            response(false, "Enter your medical specialty.");
        }

        if ($role == "doctor" && !$signature) {
            response(false, "Enter your professional signature name.");
        }

        try {
            $stmt = $conn->prepare(
                "INSERT INTO users
                (name,email,password,role,specialty,signature)
                VALUES (?,?,?,?,?,?)"
            );

            $stmt->execute([
                $name,
                $email,
                password_hash($pass, PASSWORD_DEFAULT),
                $role,
                $role == "doctor" ? $specialty : null,
                $role == "doctor" ? $signature : null
            ]);

            sendMail(
                $email,
                "Welcome to City Hospital",
                "<h2>Welcome, $name!</h2>
                <p>Your account has been created successfully.</p>"
            );

            response(true, "Registration successful! Please login.");

        } catch (PDOException $e) {
            response(false, "Email already registered or registration failed.");
        }
    }

    /* LOGIN */

    if ($action == "login") {

        $email = clean($_POST['email'] ?? '');
        $pass = $_POST['password'] ?? '';
        $role = $_POST['role'] ?? '';

        $stmt = $conn->prepare(
            "SELECT * FROM users WHERE email=? AND role=?"
        );

        $stmt->execute([$email, $role]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($pass, $user['password'])) {

            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name'] = $user['name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['email'] = $user['email'];

            response(true, "Login successful.");
        }

        response(false, "Incorrect email, password or account type.");
    }

    /* LOGOUT */

    if ($action == "logout") {

        $_SESSION = [];
        session_destroy();

        response(true, "Logged out successfully.");
    }

    /* SEARCH DOCTORS */

    if ($action == "search_doctors") {

        requireRole("patient");

        $search = "%" . clean($_POST['search'] ?? '') . "%";

        $stmt = $conn->prepare(
            "SELECT id,name,specialty
             FROM users
             WHERE role='doctor'
             AND (name LIKE ? OR specialty LIKE ?)
             ORDER BY name"
        );

        $stmt->execute([$search, $search]);

        response(true, "Doctors loaded.", [
            "doctors" => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    /* BOOK APPOINTMENT */

    if ($action == "book") {

        requireRole("patient");

        $doctor = (int)($_POST['doctor_id'] ?? 0);
        $date = clean($_POST['date'] ?? '');

        $timestamp = strtotime($date);

        if (!$timestamp || $timestamp <= time()) {
            response(false, "Choose a valid future appointment date.");
        }

        $stmt = $conn->prepare(
            "SELECT id,name,email FROM users
             WHERE id=? AND role='doctor'"
        );

        $stmt->execute([$doctor]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            response(false, "Doctor not found.");
        }

        $stmt = $conn->prepare(
            "INSERT INTO appointments
            (patient_id,doctor_id,appointment_date)
            VALUES (?,?,?)"
        );

        $stmt->execute([
            $_SESSION['user_id'],
            $doctor,
            date("Y-m-d H:i:s", $timestamp)
        ]);

        $patientName = htmlspecialchars($_SESSION['name']);
        $doctorName = htmlspecialchars($doc['name']);
        $dateText = date("d M Y h:i A", $timestamp);

        sendMail(
            $_SESSION['email'] ?? SMTP_USER,
            "Appointment Request Submitted",
            "<h2>Appointment submitted</h2>
             <p>Doctor: $doctorName</p>
             <p>Date: $dateText</p>
             <p>Status: Pending</p>"
        );

        sendMail(
            $doc['email'],
            "New Appointment Request",
            "<h2>New patient appointment</h2>
             <p>Patient: $patientName</p>
             <p>Date: $dateText</p>"
        );

        response(true, "Appointment booked. Email notification attempted.");
    }

    /* MY APPOINTMENTS */

    if ($action == "my_appointments") {

        requireRole("patient");

        $stmt = $conn->prepare(
            "SELECT a.*,u.name AS doctor_name,
             u.specialty
             FROM appointments a
             JOIN users u ON a.doctor_id=u.id
             WHERE a.patient_id=?
             ORDER BY a.appointment_date DESC"
        );

        $stmt->execute([$_SESSION['user_id']]);

        response(true, "Appointments loaded.", [
            "appointments" => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    /* DOCTOR APPOINTMENTS */

    if ($action == "doctor_appointments") {

        requireRole("doctor");

        $stmt = $conn->prepare(
            "SELECT a.*,u.name AS patient_name,
             u.email AS patient_email
             FROM appointments a
             JOIN users u ON a.patient_id=u.id
             WHERE a.doctor_id=?
             ORDER BY a.appointment_date DESC"
        );

        $stmt->execute([$_SESSION['user_id']]);

        response(true, "Appointments loaded.", [
            "appointments" => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    /* ACCEPT OR REJECT APPOINTMENT */

    if ($action == "update_appointment") {

        requireRole("doctor");

        $id = (int)($_POST['id'] ?? 0);
        $status = $_POST['status'] ?? '';

        if (!in_array($status, ['Accepted', 'Rejected', 'Completed'], true)) {
            response(false, "Invalid status.");
        }

        $stmt = $conn->prepare(
            "SELECT a.*,u.email,u.name
             FROM appointments a
             JOIN users u ON a.patient_id=u.id
             WHERE a.id=? AND a.doctor_id=?"
        );

        $stmt->execute([$id, $_SESSION['user_id']]);
        $appointment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$appointment) {
            response(false, "Appointment not found.");
        }

        $stmt = $conn->prepare(
            "UPDATE appointments SET status=?
             WHERE id=? AND doctor_id=?"
        );

        $stmt->execute([
            $status, $id, $_SESSION['user_id']
        ]);

        sendMail(
            $appointment['email'],
            "Appointment " . $status,
            "<h2>Appointment Update</h2>
             <p>Dear " .
             htmlspecialchars($appointment['name']) .
             ", your appointment status is " . $status . ".</p>"
        );

        response(true, "Appointment updated. Email notification attempted.");
    }

    /* CREATE PRESCRIPTION */

    if ($action == "prescription") {

        requireRole("doctor");

        $appointment = (int)($_POST['appointment_id'] ?? 0);
        $medicine = clean($_POST['medicine'] ?? '');
        $advice = clean($_POST['advice'] ?? '');

        if (!$medicine) {
            response(false, "Enter medicine details.");
        }

        $stmt = $conn->prepare(
            "SELECT a.patient_id,u.email,u.name
             FROM appointments a
             JOIN users u ON a.patient_id=u.id
             WHERE a.id=? AND a.doctor_id=?
             AND a.status IN ('Accepted','Completed')"
        );

        $stmt->execute([$appointment, $_SESSION['user_id']]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$patient) {
            response(false, "Accepted appointment not found.");
        }

        $stmt = $conn->prepare(
            "INSERT INTO prescriptions
            (appointment_id,patient_id,doctor_id,medicine,advice)
            VALUES (?,?,?,?,?)"
        );

        $stmt->execute([
            $appointment,
            $patient['patient_id'],
            $_SESSION['user_id'],
            $medicine,
            $advice
        ]);

        $doctor = htmlspecialchars($_SESSION['name']);
        $signature = htmlspecialchars($_SESSION['name']);
        $medicineSafe = nl2br(htmlspecialchars($medicine));
        $adviceSafe = nl2br(htmlspecialchars($advice));

        sendMail(
            $patient['email'],
            "New Prescription - City Hospital",
            "<h2>Medical Prescription</h2>
             <p>Patient: " .
             htmlspecialchars($patient['name']) . "</p>
             <p>Doctor: $doctor</p>
             <hr>
             <h3>Medicine</h3>
             <p>$medicineSafe</p>
             <h3>Advice</h3>
             <p>$adviceSafe</p>
             <br>
             <p>Signature: $signature</p>"
        );

        response(true, "Prescription saved. Email notification attempted.");
    }

    /* CREATE MEDICAL REPORT */

    if ($action == "report") {

        requireRole("doctor");

        $patientId = (int)($_POST['patient_id'] ?? 0);
        $report = clean($_POST['report'] ?? '');

        if (!$report) {
            response(false, "Enter report details.");
        }

        $stmt = $conn->prepare(
            "SELECT u.email,u.name
             FROM users u
             WHERE u.id=? AND u.role='patient'
             AND EXISTS (
                SELECT 1 FROM appointments a
                WHERE a.patient_id=u.id
                AND a.doctor_id=?
                AND a.status IN ('Accepted','Completed')
             )"
        );

        $stmt->execute([$patientId, $_SESSION['user_id']]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$patient) {
            response(false, "Patient not found in your appointments.");
        }

        $stmt = $conn->prepare(
            "INSERT INTO reports(patient_id,doctor_id,report)
             VALUES(?,?,?)"
        );

        $stmt->execute([
            $patientId,
            $_SESSION['user_id'],
            $report
        ]);

        sendMail(
            $patient['email'],
            "Your Medical Report is Available",
            "<h2>Hello " .
            htmlspecialchars($patient['name']) .
            "</h2>
            <p>Your doctor has added a medical report.</p>
            <p>Please login to your patient portal to view it.</p>"
        );

        response(true, "Report saved. Email notification attempted.");
    }

    /* PATIENT RECORDS */

    if ($action == "my_records") {

        requireRole("patient");

        $id = $_SESSION['user_id'];

        $stmt = $conn->prepare(
            "SELECT p.*,u.name AS doctor_name
             FROM prescriptions p
             JOIN users u ON p.doctor_id=u.id
             WHERE p.patient_id=?
             ORDER BY p.created_at DESC"
        );

        $stmt->execute([$id]);
        $prescriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare(
            "SELECT r.*,u.name AS doctor_name
             FROM reports r
             JOIN users u ON r.doctor_id=u.id
             WHERE r.patient_id=?
             ORDER BY r.created_at DESC"
        );

        $stmt->execute([$id]);
        $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

        response(true, "Records loaded.", [
            "prescriptions" => $prescriptions,
            "reports" => $reports
        ]);
    }

    response(false, "Invalid action.");
}

/* ================= PAGE INFORMATION ================= */

$loggedIn = isset($_SESSION['user_id']);
$role = $_SESSION['role'] ?? '';
$name = $_SESSION['name'] ?? '';

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>City Hospital Management System</title>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
    background: #f3f6fc;
    color: #26354a;
}

header {
    background: white;
    padding: 18px 7%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 2px 10px #ddd;
}

.logo {
    color: #1769aa;
    font-size: 23px;
    font-weight: bold;
}

button {
    background: #1769aa;
    color: white;
    border: none;
    padding: 11px 18px;
    border-radius: 6px;
    cursor: pointer;
}

button:hover {
    background: #10548b;
}

.logout {
    background: #e74c3c;
}

.container {
    max-width: 1100px;
    margin: 35px auto;
    padding: 15px;
}

.hero {
    background: linear-gradient(120deg,#1769aa,#35a6db);
    color: white;
    padding: 55px 35px;
    border-radius: 12px;
    margin-bottom: 25px;
}

.hero h1 {
    font-size: 34px;
    margin-bottom: 12px;
}

.hero p {
    margin-bottom: 20px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 10px;
    box-shadow: 0 3px 15px #e1e7f0;
    margin-bottom: 22px;
}

.card h2 {
    margin-bottom: 18px;
    color: #1769aa;
}

input, select, textarea {
    width: 100%;
    padding: 12px;
    border: 1px solid #d5dce7;
    border-radius: 6px;
    margin: 8px 0 15px;
    outline: none;
}

input:focus, select:focus, textarea:focus {
    border-color: #1769aa;
}

textarea {
    min-height: 90px;
    resize: vertical;
}

.form-box {
    max-width: 460px;
    margin: 35px auto;
}

.menu {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 25px;
}

.menu button {
    background: white;
    color: #1769aa;
    border: 1px solid #1769aa;
}

.menu button:hover {
    background: #1769aa;
    color: white;
}

.item {
    padding: 16px;
    border: 1px solid #e1e7f0;
    border-radius: 8px;
    margin-bottom: 12px;
}

.item h3 {
    margin-bottom: 8px;
}

.status {
    display: inline-block;
    padding: 5px 10px;
    background: #fff0ce;
    border-radius: 15px;
    font-size: 12px;
    margin: 7px 0;
}

.success {
    color: green;
    margin: 10px 0;
}

.error {
    color: red;
    margin: 10px 0;
}

.hidden {
    display: none;
}

footer {
    text-align: center;
    background: white;
    padding: 20px;
    margin-top: 50px;
    color: #777;
}

@media(max-width:600px) {
    header {
        padding: 15px;
    }

    .hero h1 {
        font-size: 25px;
    }

    .container {
        margin: 15px auto;
    }
}
</style>
</head>

<body>

<header>
    <div class="logo">✚ City Hospital</div>

    <?php if ($loggedIn): ?>
        <div>
            <span><?= htmlspecialchars($name) ?></span>
            <button class="logout" onclick="logout()">Logout</button>
        </div>
    <?php endif; ?>
</header>

<div class="container">

<?php if (!$loggedIn): ?>

    <!-- HOME PAGE -->

    <section class="hero">
        <h1>Your Health, Our Priority</h1>
        <p>Book appointments, find doctors and manage your medical records.</p>
        <button onclick="showPage('login')">Login</button>
        <button onclick="showPage('register')">Register</button>
    </section>

    <!-- LOGIN -->

    <div class="card form-box hidden" id="loginPage">

        <h2>Account Login</h2>

        <form id="loginForm">

            <label>Account Type</label>
            <select name="role" required>
                <option value="patient">Patient</option>
                <option value="doctor">Doctor</option>
            </select>

            <label>Email</label>
            <input type="email" name="email" required>

            <label>Password</label>
            <input type="password" name="password" required>

            <button type="submit">Login</button>

        </form>

        <p id="loginMessage"></p>

        <p>Don't have an account?
            <a href="#" onclick="showPage('register')">Register</a>
        </p>

    </div>

    <!-- REGISTER -->

    <div class="card form-box hidden" id="registerPage">

        <h2>Create Account</h2>

        <form id="registerForm">

            <label>Full Name</label>
            <input type="text" name="name" required>

            <label>Email</label>
            <input type="email" name="email" required>

            <label>Password (minimum 8 characters)</label>
            <input type="password" name="password" minlength="8" required>

            <label>Account Type</label>
            <select name="role" id="registerRole" required>
                <option value="patient">Patient</option>
                <option value="doctor">Doctor</option>
            </select>

            <div id="doctorFields" class="hidden">
                <label>Specialty</label>
                <input type="text" name="specialty">

                <label>Professional Signature Name</label>
                <input type="text" name="signature">
            </div>

            <button type="submit">Register</button>

        </form>

        <p id="registerMessage"></p>

        <p>Already registered?
            <a href="#" onclick="showPage('login')">Login</a>
        </p>

    </div>

<?php elseif ($role == "patient"): ?>

    <!-- PATIENT DASHBOARD -->

    <div class="hero">
        <h1>Welcome, <?= htmlspecialchars($name) ?></h1>
        <p>Patient Dashboard</p>
        <p>Manage your appointments and medical records.</p>
    </div>

    <div class="menu">
        <button onclick="patientPage('search')">Search Doctors</button>
        <button onclick="patientPage('appointments')">My Appointments</button>
        <button onclick="patientPage('records')">Medical Records</button>
    </div>

    <div id="searchPage" class="card">
        <h2>Find a Doctor</h2>

        <input type="text" id="doctorSearch"
        placeholder="Search doctor or specialty">

        <button onclick="searchDoctors()">Search</button>

        <div id="doctorResults"></div>
    </div>

    <div id="appointmentsPage" class="card hidden">
        <h2>My Appointments</h2>
        <div id="appointmentResults"></div>
    </div>

    <div id="recordsPage" class="card hidden">
        <h2>My Prescriptions</h2>
        <div id="prescriptionResults"></div>

        <h2>My Medical Reports</h2>
        <div id="reportResults"></div>
    </div>

<?php elseif ($role == "doctor"): ?>

    <!-- DOCTOR DASHBOARD -->

    <div class="hero">
        <h1>Welcome, Dr. <?= htmlspecialchars($name) ?></h1>
        <p>Doctor Dashboard</p>
        <p>Manage patient appointments and medical records.</p>
    </div>

    <div class="menu">
        <button onclick="doctorPage('appointments')">
            Appointments
        </button>

        <button onclick="doctorPage('prescription')">
            Generate Prescription
        </button>

        <button onclick="doctorPage('report')">
            Add Medical Report
        </button>
    </div>

    <div id="doctorAppointmentsPage" class="card">
        <h2>Patient Appointments</h2>
        <div id="doctorAppointmentResults"></div>
    </div>

    <div id="prescriptionPage" class="card hidden">
        <h2>Generate Prescription</h2>

        <form id="prescriptionForm">

            <label>Accepted Appointment</label>
            <select name="appointment_id" id="prescriptionAppointment" required>
                <option value="">Select Appointment</option>
            </select>

            <label>Medicine and Dosage</label>
            <textarea name="medicine" required
            placeholder="Enter medicine and instructions"></textarea>

            <label>Doctor's Advice</label>
            <textarea name="advice"
            placeholder="Enter doctor's advice"></textarea>

            <p>Doctor's signature: <?= htmlspecialchars($name) ?></p>

            <button type="submit">Generate Prescription</button>

        </form>

        <p id="prescriptionMessage"></p>
    </div>

    <div id="reportPage" class="card hidden">
        <h2>Add Patient Medical Report</h2>

        <form id="reportForm">

            <label>Patient</label>
            <select name="patient_id" id="reportPatient" required>
                <option value="">Select Patient</option>
            </select>

            <label>Medical Report</label>
            <textarea name="report" required
            placeholder="Enter report details"></textarea>

            <button type="submit">Save Report & Notify Patient</button>

        </form>

        <p id="reportMessage"></p>
    </div>

<?php endif; ?>

</div>

<footer>
    © 2026 City Hospital Management System
</footer>

<script>

/* ================= AJAX COMMON FUNCTION ================= */

const csrfToken = <?= json_encode($_SESSION['csrf']) ?>;

function ajax(action, data, callback) {

    data.action = action;
    data.csrf = csrfToken;

    $.ajax({
        url: "index.php",
        type: "POST",
        data: data,
        dataType: "json",

        success: function(response) {
            callback(response);
        },

        error: function() {
            alert("Server error. Check your PHP code and database.");
        }
    });
}

/* ================= COMMON FUNCTIONS ================= */

function escapeHTML(value) {
    return $('<div>').text(value ?? '').html();
}

function showPage(page) {

    $("#loginPage, #registerPage").hide();

    if (page == "login") {
        $("#loginPage").show();
    } else {
        $("#registerPage").show();
    }
}

function logout() {

    ajax("logout", {}, function(r) {
        location.reload();
    });
}

/* ================= REGISTRATION ================= */

$("#registerRole").on("change", function() {

    if ($(this).val() == "doctor") {
        $("#doctorFields").show();
        $("#doctorFields input").prop("required", true);
    } else {
        $("#doctorFields").hide();
        $("#doctorFields input").prop("required", false);
    }
});

$("#registerForm").on("submit", function(e) {

    e.preventDefault();

    ajax("register", $(this).serializeObject(), function(r) {

        $("#registerMessage")
            .text(r.message)
            .attr("class", r.success ? "success" : "error");

        if (r.success) {
            $("#registerForm")[0].reset();
            showPage("login");
        }
    });
});

/* ================= LOGIN ================= */

$("#loginForm").on("submit", function(e) {

    e.preventDefault();

    ajax("login", $(this).serializeObject(), function(r) {

        $("#loginMessage")
            .text(r.message)
            .attr("class", r.success ? "success" : "error");

        if (r.success) {
            location.reload();
        }
    });
});

/* ================= FORM SERIALIZE ================= */

$.fn.serializeObject = function() {

    let result = {};

    $.each(this.serializeArray(), function() {
        result[this.name] = this.value;
    });

    return result;
};

/* ================= PATIENT FUNCTIONS ================= */

function patientPage(page) {

    $("#searchPage, #appointmentsPage, #recordsPage").hide();

    if (page == "search") {
        $("#searchPage").show();
    }

    if (page == "appointments") {
        $("#appointmentsPage").show();
        loadPatientAppointments();
    }

    if (page == "records") {
        $("#recordsPage").show();
        loadRecords();
    }
}

function searchDoctors() {

    ajax("search_doctors", {
        search: $("#doctorSearch").val()
    }, function(r) {

        let html = "";

        if (r.doctors && r.doctors.length) {

            r.doctors.forEach(function(d) {

                html += `
                    <div class="item">
                        <h3>Dr. ${escapeHTML(d.name)}</h3>
                        <p>${escapeHTML(d.specialty)}</p>

                        <label>Appointment Date</label>
                        <input type="datetime-local"
                        id="date${d.id}">

                        <button onclick="bookAppointment(${d.id})">
                            Book Appointment
                        </button>
                    </div>
                `;
            });

        } else {
            html = "<p>No doctors found.</p>";
        }

        $("#doctorResults").html(html);
    });
}

function bookAppointment(id) {

    let date = $("#date" + id).val();

    if (!date) {
        alert("Please select appointment date.");
        return;
    }

    ajax("book", {
        doctor_id: id,
        date: date
    }, function(r) {
        alert(r.message);
    });
}

function loadPatientAppointments() {

    ajax("my_appointments", {}, function(r) {

        let html = "";

        r.appointments.forEach(function(a) {

            html += `
                <div class="item">
                    <h3>Dr. ${escapeHTML(a.doctor_name)}</h3>
                    <p>${escapeHTML(a.specialty)}</p>
                    <p>Date: ${escapeHTML(a.appointment_date)}</p>
                    <span class="status">${escapeHTML(a.status)}</span>
                </div>
            `;
        });

        $("#appointmentResults").html(
            html || "<p>No appointments found.</p>"
        );
    });
}

function loadRecords() {

    ajax("my_records", {}, function(r) {

        let prescriptions = "";
        let reports = "";

        r.prescriptions.forEach(function(p) {

            prescriptions += `
                <div class="item">
                    <h3>Dr. ${escapeHTML(p.doctor_name)}</h3>
                    <p><b>Medicine:</b><br>
                    ${escapeHTML(p.medicine).replace(/\n/g, "<br>")}</p>

                    <p><b>Advice:</b><br>
                    ${escapeHTML(p.advice)}</p>

                    <p><i>Doctor's signature: ${escapeHTML(p.doctor_name)}</i></p>
                    <p>${escapeHTML(p.created_at)}</p>
                    <button onclick="printItem(this)">Print</button>
                </div>
            `;
        });

        r.reports.forEach(function(p) {

            reports += `
                <div class="item">
                    <h3>Dr. ${escapeHTML(p.doctor_name)}</h3>
                    <p>${escapeHTML(p.report)}</p>
                    <p>${escapeHTML(p.created_at)}</p>
                </div>
            `;
        });

        $("#prescriptionResults").html(
            prescriptions || "<p>No prescriptions available.</p>"
        );

        $("#reportResults").html(
            reports || "<p>No reports available.</p>"
        );
    });
}

/* ================= DOCTOR FUNCTIONS ================= */

function doctorPage(page) {

    $("#doctorAppointmentsPage, #prescriptionPage, #reportPage").hide();

    if (page == "appointments") {
        $("#doctorAppointmentsPage").show();
        loadDoctorAppointments();
    }

    if (page == "prescription") {
        $("#prescriptionPage").show();
        loadDoctorAppointments();
    }

    if (page == "report") {
        $("#reportPage").show();
        loadDoctorAppointments();
    }
}

function loadDoctorAppointments() {

    ajax("doctor_appointments", {}, function(r) {

        let html = "";
        let prescriptionOptions = '<option value="">Select Appointment</option>';
        let patientOptions = '<option value="">Select Patient</option>';

        r.appointments.forEach(function(a) {

            html += `
                <div class="item">
                    <h3>${escapeHTML(a.patient_name)}</h3>
                    <p>${escapeHTML(a.patient_email)}</p>
                    <p>${escapeHTML(a.appointment_date)}</p>
                    <span class="status">${escapeHTML(a.status)}</span>
                    <br>
                    <button onclick="updateAppointment(${a.id},'Accepted')">
                        Accept
                    </button>
                    <button onclick="updateAppointment(${a.id},'Rejected')">
                        Reject
                    </button>
                    <button onclick="updateAppointment(${a.id},'Completed')">
                        Complete
                    </button>
                </div>
            `;

            if (a.status == "Accepted" || a.status == "Completed") {

                prescriptionOptions += `
                    <option value="${a.id}">
                        ${escapeHTML(a.patient_name)} - ${a.id}
                    </option>
                `;

                patientOptions += `
                    <option value="${a.patient_id}">
                        ${escapeHTML(a.patient_name)}
                    </option>
                `;
            }
        });

        $("#doctorAppointmentResults").html(
            html || "<p>No appointments found.</p>"
        );

        $("#prescriptionAppointment").html(prescriptionOptions);
        $("#reportPatient").html(patientOptions);
    });
}

function updateAppointment(id, status) {

    ajax("update_appointment", {
        id: id,
        status: status
    }, function(r) {

        alert(r.message);
        loadDoctorAppointments();
    });
}

/* ================= PRESCRIPTION ================= */

$("#prescriptionForm").on("submit", function(e) {

    e.preventDefault();

    ajax("prescription", $(this).serializeObject(), function(r) {

        $("#prescriptionMessage")
            .text(r.message)
            .attr("class", r.success ? "success" : "error");

        if (r.success) {
            $("#prescriptionForm")[0].reset();
        }
    });
});

/* ================= REPORT ================= */

$("#reportForm").on("submit", function(e) {

    e.preventDefault();

    ajax("report", $(this).serializeObject(), function(r) {

        $("#reportMessage")
            .text(r.message)
            .attr("class", r.success ? "success" : "error");

        if (r.success) {
            $("#reportForm")[0].reset();
        }
    });
});

/* ================= PRINT ================= */

function printItem(button) {

    let content = $(button).closest(".item").clone();

    content.find("button").remove();

    let win = window.open("", "_blank");

    win.document.write(`
        <html>
        <head>
            <title>Medical Prescription</title>
            <style>
                body {font-family:Arial;padding:30px;}
                .item {border:1px solid #ddd;padding:20px;}
            </style>
        </head>
        <body>${content.html()}</body>
        </html>
    `);

    win.document.close();
    win.print();
}

</script>

</body>
</html>
