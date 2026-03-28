<?php
require 'vendor/autoload.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$conn = new mysqli("localhost", "root", "", "iapes_db");
if($conn->connect_error) die("Connection failed: ".$conn->connect_error);

       // Add this check at the very top of your logic or where you handle the form display
if (isset($_GET['token']) && (empty($_GET['token']) || $_GET['token'] === 'null')) {
    die("Error: Invalid or missing verification token.");
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {

       // --- CASE A: INITIAL VERIFICATION ---

if (isset($_POST['email']) && !isset($_POST['full_name'])) {
    header('Content-Type: application/json');
    $email = $conn->real_escape_string($_POST['email']);

    // 1. Check if ANY record for this email is already 'applied'
    // Fetch the application_code specifically
    $status_check = "SELECT application_code FROM applications WHERE email = '$email' AND status = 'applied' LIMIT 1";
    $status_result = $conn->query($status_check);

    if ($status_result->num_rows > 0) {
        $row = $status_result->fetch_assoc();
        $appCode = $row['application_code']; // Get the code from DB

        echo json_encode([
            "status" => "error", 
            "message" => "An application with this email has already been submitted and is under review.. Your Application Code is: " . $appCode
        ]);
        exit;
    }

    // 2. If not applied, check if we need to update a pending record or insert a new one
    $check_pending = "SELECT id FROM applications WHERE email = '$email' AND status != 'applied' LIMIT 1";
    $pending_result = $conn->query($check_pending);
    $token = bin2hex(random_bytes(16)); 
    if (empty($token)) {
        echo json_encode(["status" => "error", "message" => "Security token generation failed."]);
        exit;
    }

    if ($pending_result->num_rows > 0) {
        // Update existing non-applied record with a new token
        $row = $pending_result->fetch_assoc();
        $row_id = $row['id'];
        $update_sql = "UPDATE applications SET verification_token = '$token', updated_at = NOW() WHERE id = '$row_id'";
        $conn->query($update_sql);
    } else {
        // Create brand new record
       /* LOGIC: 
       We no longer 'Block' based on status. 
       Instead, we always create a NEW record with status 'pending'.
       This allows users who were 'Rejected' or 'Applied' before to start a NEW session.
    */

    $insert_sql = "INSERT INTO applications (
                        email, 
                        verification_token, 
                        status, 
                        created_at, 
                        updated_at
                   ) VALUES (
                        '$email', 
                        '$token', 
                        'pending', 
                        NOW(), 
                        NOW()
                   )";
    
    if ($conn->query($insert_sql)) {
        // Send the Email using PHPMailer
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.hostinger.com'; 
            $mail->SMTPAuth   = true;
            $mail->Username   = 'unnat@happy.techstrota.com'; 
            $mail->Password   = 'Vinayak@!@#123'; 
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; 
            $mail->Port       = 465;

            $mail->setFrom('unnat@happy.techstrota.com', 'TechStrota Team');
            $mail->addAddress($email);

            // The link includes the unique token for THIS specific new row
            $verification_link = "http://localhost/test/form.html?token=$token&email=$email";
            
            $mail->isHTML(true);
            $mail->Subject = 'Verify Your Email - New Application';
            $mail->Body    = "<h3>Start New Application</h3>
                              <p>A new application request was received. Click below to verify:</p>
                              <p><a href='$verification_link' style='background:#f4a340; color:white; padding:10px 20px; text-decoration:none; border-radius:5px;'>Verify & Open Form</a></p>
                              <p style='font-size:11px; color:gray;'>If you didn't request this, please ignore this email.</p>";

            $mail->send();
            echo json_encode(["status" => "success", "message" => "New verification link sent!"]);

        } catch (Exception $e) {
            // If mail fails, delete the 'pending' row we just made to keep DB clean
            $conn->query("DELETE FROM applications WHERE verification_token = '$token'");
            echo json_encode(["status" => "error", "message" => "Mailer Error: " . $mail->ErrorInfo]);
        }
    } else {
        echo json_encode(["status" => "error", "message" => "Database Error: Could not initiate application."]);
    }
    exit;
}

    // --- CASE B: FULL FORM SUBMISSION ---
    else if (isset($_POST['full_name'])) {
        $email = $conn->real_escape_string($_POST['email']);
        $token = isset($_POST['token']) ? $conn->real_escape_string($_POST['token']) : '';

        // 1. Verify Token and Expiry
        $sql = "SELECT id FROM applications 
                WHERE email = '$email' 
                AND verification_token = '$token' 
                AND status = 'pending'
                AND updated_at >= NOW() - INTERVAL 5 MINUTE";
        
        $check = $conn->query($sql);
        
        if ($check->num_rows === 0) {
            $conn->query("UPDATE applications SET verification_token = NULL WHERE email = '$email' AND status = 'pending'");
            http_response_code(403);
            die("Security Error: Link has expired. Please request a new link.");
        }

        $row_id = $check->fetch_assoc()['id'];

        // 2. Capture ALL Form Inputs
        $name    = $conn->real_escape_string($_POST['full_name']);
        $phone   = $conn->real_escape_string($_POST['phone']);
        $college = $conn->real_escape_string($_POST['college']);
        $degree  = $conn->real_escape_string($_POST['degree']);
        $year    = $conn->real_escape_string($_POST['year']);
        $cgpa    = $conn->real_escape_string($_POST['cgpa']);
        $domain  = $conn->real_escape_string($_POST['domain']);
        $duration = $conn->real_escape_string($_POST['duration']);
        $duration_unit = $conn->real_escape_string($_POST['duration_unit']);
        $skills  = $conn->real_escape_string($_POST['skills']);

        // 3. File Upload Processing
        $resume_path = "uploads/" . time() . "_" . str_replace(' ', '_', $_FILES['resume']['name']);
        if (!is_dir('uploads')) mkdir('uploads', 0777, true);
        move_uploaded_file($_FILES['resume']['tmp_name'], $resume_path);

        // 4. App Code Generation
        $current_date = date("dmy"); // e.g., 270326
        $res = $conn->query("SELECT application_code FROM applications 
                            WHERE application_code LIKE 'APP/$current_date/%' 
                            ORDER BY application_code DESC LIMIT 1");

        $new_num = ($res->num_rows > 0) ? ((int)substr($res->fetch_assoc()['application_code'], -3) + 1) : 1;
        $app_code = "APP/$current_date/" . str_pad($new_num, 3, "0", STR_PAD_LEFT);

        // 5. Update Application Record
        $sql = "UPDATE applications SET 
                application_code = '$app_code', 
                name = '$name', 
                phone = '$phone',
                college = '$college',
                degree = '$degree',
                year = '$year',
                cgpa = '$cgpa',
                domain = '$domain',
                duration = '$duration',
                duration_unit = '$duration_unit',
                skills = '$skills',
                resume_path = '$resume_path',
                status = 'applied', 
                verification_token = NULL 
                WHERE id = '$row_id'";

        if ($conn->query($sql)) {
            // After successful INSERT/UPDATE and generating the code:
            echo "Success! Your application has been submitted. Your Application Code is: <strong>$app_code</strong>";
        } else {
            http_response_code(500);
            echo "Database Error: " . $conn->error;
        }
    }
}
?>