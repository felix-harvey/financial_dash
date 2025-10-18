<?php
declare(strict_types=1);

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

// Check if user is logged in
if (empty($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

try {
    require_once __DIR__ . '/database.php';
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    
    // Load current user
    $u = $db->prepare("SELECT id, name, username, role FROM users WHERE id = ?");
    $u->execute([$user_id]);
    $user = $u->fetch();
    if (!$user) {
        header("Location: login.php");
        exit;
    }
} catch (Exception $e) {
    error_log("Database error: " . $e->getMessage());
    http_response_code(500);
    echo "Database connection error.";
    exit;
}

// Initialize empty arrays for data
$receipts = [];
$payments = [];
$customers = [];

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'generate_receipt') {
            // Validate required fields
            $required = ['payment_id'];
            foreach ($required as $field) {
                if (empty($_POST[$field])) {
                    throw new Exception("Missing required field: $field");
                }
            }
            
            // Get payment details
            $payment_stmt = $db->prepare("
                SELECT p.*, c.name as contact_name, c.address, c.email, c.phone, 
                       i.invoice_number, i.issue_date, i.due_date
                FROM payments p 
                LEFT JOIN contacts c ON p.contact_id = c.id 
                LEFT JOIN invoices i ON p.invoice_id = i.id 
                WHERE p.id = ?
            ");
            $payment_stmt->execute([$_POST['payment_id']]);
            $payment = $payment_stmt->fetch();
            
            if (!$payment) {
                throw new Exception("Payment not found");
            }
            
            // Generate receipt number
            $receipt_number = "RCP-" . date('Ymd') . "-" . str_pad($payment['id'], 4, '0', STR_PAD_LEFT);
            
            // Insert receipt into database
            $stmt = $db->prepare("
                INSERT INTO receipts (receipt_number, payment_id, contact_id, receipt_date, amount, 
                                     payment_method, reference_number, notes, created_by) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $receipt_date = $_POST['receipt_date'] ?? date('Y-m-d');
            $notes = $_POST['notes'] ?? '';
            
            $stmt->execute([
                $receipt_number,
                $_POST['payment_id'],
                $payment['contact_id'],
                $receipt_date,
                $payment['amount'],
                $payment['payment_method'],
                $payment['reference_number'] ?? null,
                $notes,
                $user_id
            ]);
            
            $receipt_id = $db->lastInsertId();
            
            $_SESSION['success_message'] = "Receipt generated successfully!";
            $_SESSION['generated_receipt_id'] = $receipt_id;
            
        } elseif ($_POST['action'] === 'send_receipt') {
            // Send receipt logic (you can integrate with email service here)
            $receipt_id = $_POST['receipt_id'];
            $getReceipt = $db->prepare("
                SELECT r.receipt_number, c.name, c.email 
                FROM receipts r 
                JOIN contacts c ON r.contact_id = c.id 
                WHERE r.id = ?
            ");
            $getReceipt->execute([$receipt_id]);
            $receipt = $getReceipt->fetch();
            
            $_SESSION['success_message'] = "Receipt " . ($receipt['receipt_number'] ?? '') . " sent to " . ($receipt['name'] ?? 'customer') . "!";
        }
    } catch (Exception $e) {
        $_SESSION['error_message'] = "Error: " . $e->getMessage();
    }
    header("Location: receipt_generation.php");
    exit;
}

// Handle receipt download/print
if (isset($_GET['download']) && is_numeric($_GET['download'])) {
    $receipt_id = (int)$_GET['download'];
    
    try {
        // Get receipt details
        $receipt_stmt = $db->prepare("
            SELECT r.*, c.name as contact_name, c.address, c.email, c.phone, 
                   p.payment_date, p.invoice_id, i.invoice_number
            FROM receipts r 
            JOIN payments p ON r.payment_id = p.id 
            JOIN contacts c ON r.contact_id = c.id 
            LEFT JOIN invoices i ON p.invoice_id = i.id 
            WHERE r.id = ?
        ");
        $receipt_stmt->execute([$receipt_id]);
        $receipt = $receipt_stmt->fetch();
        
        if ($receipt) {
            // Generate PDF receipt
            require_once __DIR__ . '/tcpdf/tcpdf.php';
            
            // Create new PDF document
            $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);
            
            // Set document information
            $pdf->SetCreator(PDF_CREATOR);
            $pdf->SetAuthor('Financial Dashboard');
            $pdf->SetTitle('Receipt ' . $receipt['receipt_number']);
            $pdf->SetSubject('Payment Receipt');
            
            // Set default header data
            $pdf->SetHeaderData('', 0, 'Payment Receipt', '');
            
            // Set header and footer fonts
            $pdf->setHeaderFont(Array(PDF_FONT_NAME_MAIN, '', PDF_FONT_SIZE_MAIN));
            $pdf->setFooterFont(Array(PDF_FONT_NAME_DATA, '', PDF_FONT_SIZE_DATA));
            
            // Set default monospaced font
            $pdf->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);
            
            // Set margins
            $pdf->SetMargins(15, 15, 15);
            $pdf->SetHeaderMargin(5);
            $pdf->SetFooterMargin(10);
            
            // Set auto page breaks
            $pdf->SetAutoPageBreak(TRUE, 15);
            
            // Add a page
            $pdf->AddPage();
            
            // Content
            $html = '
            <style>
                .header { text-align: center; margin-bottom: 20px; }
                .receipt-number { font-size: 18px; font-weight: bold; margin-bottom: 10px; }
                .section { margin-bottom: 15px; }
                .label { font-weight: bold; }
                .table { width: 100%; border-collapse: collapse; margin-top: 20px; }
                .table th, .table td { border: 1px solid #ddd; padding: 8px; text-align: left; }
                .table th { background-color: #f2f2f2; }
                .total { font-weight: bold; font-size: 16px; }
                .footer { margin-top: 30px; text-align: center; font-size: 12px; color: #666; }
            </style>
            
            <div class="header">
                <h1>PAYMENT RECEIPT</h1>
                <div class="receipt-number">Receipt No: ' . $receipt['receipt_number'] . '</div>
            </div>
            
            <div class="section">
                <div><span class="label">Date:</span> ' . date('F j, Y', strtotime($receipt['receipt_date'])) . '</div>
            </div>
            
            <div class="section">
                <div class="label">Received From:</div>
                <div>' . htmlspecialchars($receipt['contact_name']) . '</div>
                <div>' . htmlspecialchars($receipt['address'] ?? '') . '</div>
                <div>' . htmlspecialchars($receipt['email'] ?? '') . '</div>
                <div>' . htmlspecialchars($receipt['phone'] ?? '') . '</div>
            </div>
            
            <table class="table">
                <thead>
                    <tr>
                        <th>Description</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Payment for ' . ($receipt['invoice_number'] ? 'Invoice ' . $receipt['invoice_number'] : 'Services') . '</td>
                        <td>₱' . number_format($receipt['amount'], 2) . '</td>
                    </tr>
                </tbody>
            </table>
            
            <div class="section">
                <div class="total">Total Amount: ₱' . number_format($receipt['amount'], 2) . '</div>
                <div><span class="label">Payment Method:</span> ' . $receipt['payment_method'] . '</div>
                <div><span class="label">Reference No:</span> ' . ($receipt['reference_number'] ?? 'N/A') . '</div>
            </div>';
            
            if (!empty($receipt['notes'])) {
                $html .= '<div class="section">
                    <div class="label">Notes:</div>
                    <div>' . htmlspecialchars($receipt['notes']) . '</div>
                </div>';
            }
            
            $html .= '
            <div class="footer">
                <p>Thank you for your payment!</p>
                <p>Generated on ' . date('F j, Y g:i A') . '</p>
            </div>';
            
            // Output HTML content
            $pdf->writeHTML($html, true, false, true, false, '');
            
            // Close and output PDF document
            $pdf->Output('receipt_' . $receipt['receipt_number'] . '.pdf', 'D');
            exit;
        } else {
            $_SESSION['error_message'] = "Receipt not found";
            header("Location: receipt_generation.php");
            exit;
        }
    } catch (Exception $e) {
        error_log("PDF generation error: " . $e->getMessage());
        $_SESSION['error_message'] = "Error generating PDF: " . $e->getMessage();
        header("Location: receipt_generation.php");
        exit;
    }
}

// Get messages
$success_message = $_SESSION['success_message'] ?? '';
$error_message = $_SESSION['error_message'] ?? '';
$generated_receipt_id = $_SESSION['generated_receipt_id'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message'], $_SESSION['generated_receipt_id']);

// Fetch data from database
try {
    // Fetch receipts
    $receipts_stmt = $db->query("
        SELECT r.*, c.name as contact_name, p.payment_date, i.invoice_number 
        FROM receipts r 
        JOIN payments p ON r.payment_id = p.id 
        JOIN contacts c ON r.contact_id = c.id 
        LEFT JOIN invoices i ON p.invoice_id = i.id 
        ORDER BY r.receipt_date DESC, r.id DESC
    ");
    $receipts = $receipts_stmt->fetchAll();
    
    // Fetch completed payments without receipts
    $payments_stmt = $db->query("
        SELECT p.*, c.name as contact_name, i.invoice_number 
        FROM payments p 
        LEFT JOIN contacts c ON p.contact_id = c.id 
        LEFT JOIN invoices i ON p.invoice_id = i.id 
        LEFT JOIN receipts r ON p.id = r.payment_id 
        WHERE p.status = 'Completed' AND r.id IS NULL 
        ORDER BY p.payment_date DESC
    ");
    $payments = $payments_stmt->fetchAll();
    
    // Fetch customers
    $customers_stmt = $db->query("SELECT id, name FROM contacts WHERE type = 'Customer' ORDER BY name");
    $customers = $customers_stmt->fetchAll();
    
} catch (Exception $e) {
    error_log("Data fetch error: " . $e->getMessage());
    // Use empty arrays if database fetch fails
}

// Function to get notifications
function getNotifications(PDO $db, int $user_id): array {
    try {
        $stmt = $db->prepare("
            SELECT * FROM notifications 
            WHERE (user_id = ? OR user_id IS NULL) 
            AND (is_read = 0 OR is_read IS NULL)
            ORDER BY created_at DESC 
            LIMIT 10
        ");
        $stmt->execute([$user_id]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Notifications error: " . $e->getMessage());
        return [];
    }
}

// Fetch notifications
$notifications = getNotifications($db, $user_id);
$unread_notifications = array_filter($notifications, fn($n) => empty($n['is_read']));

// Handle logout
if (isset($_GET['logout']) && $_GET['logout'] === 'true') {
    $_SESSION = [];
    session_destroy();
    header("Location: login.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt Generation | Financial Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        'primary-green': '#28644c',
                        'sidebar-green': '#2f855A',
                        'white': '#ffffff',
                        'gray-bg': '#f3f4f6',
                        'notification-red': '#ef4444',
                        'hover-state': 'rgba(255, 255, 255, 0.3)',
                        'dark-text': '#1f2937',
                    }
                }
            }
        }
    </script>
    <style>
        .hamburger-line {
            width: 24px;
            height: 3px;
            background-color: #FFFFFF;
            margin: 4px 0;
            transition: all 0.3s;
        }
        .sidebar-item.active {
            background-color: rgba(255, 255, 255, 0.2);
            border-left: 4px solid white;
        }
        .sidebar-item:hover {
            background-color: rgba(255, 255, 255, 0.1);
        }
        .card-shadow {
            box-shadow: 0px 2px 6px rgba(0,0,0,0.08);
        }
        .status-badge {
            padding: 0.25rem 0.5rem;
            font-size: 0.75rem;
            border-radius: 9999px;
        }
        .status-completed {
            background-color: rgba(104, 211, 145, 0.1);
            color: #68D391;
        }
        .status-pending {
            background-color: rgba(251, 191, 36, 0.1);
            color: #F59E0B;
        }
        .status-overdue {
            background-color: rgba(239, 68, 68, 0.1);
            color: #EF4444;
        }
        .status-processing {
            background-color: rgba(59, 130, 246, 0.1);
            color: #3B82F6;
        }
        #sidebar {
            transition: transform 0.3s ease-in-out;
            background-color: #2f855A;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        
        #hamburger-btn {
            display: block !important;
        }
        
        @media (max-width: 768px) {
            #sidebar {
                transform: translateX(-100%);
                position: fixed;
                height: 100%;
                z-index: 40;
                min-height: 100vh;
            }
            #sidebar.active {
                transform: translateX(0);
            }
            .overlay {
                display: none;
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5);
                z-index: 30;
            }
            .overlay.active {
                display: block;
            }
        }
        
        @media (min-width: 769px) {
            #sidebar {
                transform: translateX(0);
            }
            #sidebar.hidden {
                transform: translateX(-100%);
                position: fixed;
            }
            .overlay {
                display: none;
            }
            #main-content.full-width {
                margin-left: 0;
                width: 100%;
            }
        }
        
        .sidebar-container {
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            background-color: #2f855A;
        }
        
        .main-footer {
            background-color: #28644c;
            color: white;
            padding: 1.5rem;
            margin-top: auto;
        }

        html, body {
            height: 100%;
        }
        
        .page-container {
            display: flex;
            min-height: 100vh;
        }
        
        .sidebar-content {
            display: flex;
            flex-direction: column;
            flex-grow: 1;
        }
        
        .submenu {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.3s ease-out;
        }
        
        .submenu.active {
            max-height: 500px;
        }
        
        .submenu-item {
            padding: 0.5rem 1rem 0.5rem 2.5rem;
            font-size: 0.85rem;
            color: rgba(255, 255, 255, 0.8);
            cursor: pointer;
            display: block;
            text-decoration: none;
        }
        
        .submenu-item:hover {
            background-color: rgba(255, 255, 255, 0.1);
            color: white;
        }
        
        .submenu-item.active {
            background-color: rgba(255, 255, 255, 0.15);
            color: white;
        }
        
        .rotate-180 {
            transform: rotate(180deg);
        }
        
        .modal {
            display: none;
            position: fixed;
            z-index: 50;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
        }
        
        .modal-content {
            background-color: #fefefe;
            margin: 10% auto;
            padding: 20px;
            border-radius: 8px;
            width: 80%;
            max-width: 500px;
        }
        
        .close-modal {
            color: #aaa;
            float: right;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
        }
        
        .form-group {
            margin-bottom: 1rem;
        }
        
        .form-label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
        }
        
        .form-input {
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
        }
        
        .form-input:focus {
            outline: none;
            border-color: #2f855A;
            box-shadow: 0 0 0 3px rgba(47, 133, 90, 0.2);
        }
        
        .btn {
            padding: 0.5rem 1rem;
            border-radius: 0.375rem;
            font-weight: 500;
            cursor: pointer;
        }
        
        .btn-primary {
            background-color: #2f855A;
            color: white;
            border: none;
        }
        
        .btn-primary:hover {
            background-color: #28644c;
        }
        
        .btn-secondary {
            background-color: #e5e7eb;
            color: #374151;
            border: none;
        }
        
        .btn-secondary:hover {
            background-color: #d1d5db;
        }
        
        .data-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .data-table th, .data-table td {
            padding: 0.75rem;
            text-align: left;
            border-bottom: 1px solid #e5e7eb;
        }
        
        .data-table th {
            background-color: #f9fafb;
            font-weight: 500;
            color: #374151;
        }
        
        .action-btn {
            padding: 0.25rem 0.5rem;
            border-radius: 0.25rem;
            font-size: 0.75rem;
            margin-right: 0.25rem;
            cursor: pointer;
        }
        
        .action-btn.view {
            background-color: #EFF6FF;
            color: #3B82F6;
            border: 1px solid #3B82F6;
        }
        
        .action-btn.edit {
            background-color: #F0FDF4;
            color: #10B981;
            border: 1px solid #10B981;
        }
        
        .action-btn.download {
            background-color: #FEF3C7;
            color: #D97706;
            border: 1px solid #D97706;
        }
        
        .tab-container {
            display: flex;
            border-bottom: 1px solid #e5e7eb;
            margin-bottom: 1rem;
        }
        
        .tab {
            padding: 0.5rem 1rem;
            cursor: pointer;
            border-bottom: 2px solid transparent;
            color: #6b7280;
        }
        
        .tab.active {
            border-bottom-color: #2f855A;
            color: #2f855A;
            font-weight: 500;
        }
        
        .tab-content {
            display: none;
        }
        
        .tab-content.active {
            display: block;
        }
        
        .receipt-preview {
            border: 1px solid #e5e7eb;
            border-radius: 0.5rem;
            padding: 1.5rem;
            background-color: white;
            max-width: 600px;
            margin: 0 auto;
        }
        
        .receipt-header {
            text-align: center;
            margin-bottom: 1.5rem;
            border-bottom: 2px solid #2f855A;
            padding-bottom: 1rem;
        }
        
        .receipt-details {
            margin-bottom: 1.5rem;
        }
        
        .receipt-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 1.5rem;
        }
        
        .receipt-table th, .receipt-table td {
            border: 1px solid #e5e7eb;
            padding: 0.75rem;
            text-align: left;
        }
        
        .receipt-table th {
            background-color: #f9fafb;
        }
        
        .receipt-footer {
            text-align: center;
            margin-top: 1.5rem;
            padding-top: 1rem;
            border-top: 1px solid #e5e7eb;
            color: #6b7280;
            font-size: 0.875rem;
        }
    </style>
</head>
<body class="bg-gray-bg">
    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>
    
    <!-- Modal for Generate Receipt -->
    <div id="generate-receipt-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4">Generate Receipt</h2>
            <form id="generate-receipt-form" method="POST">
                <input type="hidden" name="action" value="generate_receipt">
                
                <div class="form-group">
                    <label class="form-label">Payment</label>
                    <select name="payment_id" class="form-input" required id="payment-select">
                        <option value="">Select Payment</option>
                        <?php foreach ($payments as $payment): ?>
                            <option value="<?= $payment['id'] ?>" 
                                    data-contact="<?= htmlspecialchars($payment['contact_name']) ?>"
                                    data-amount="<?= $payment['amount'] ?>"
                                    data-method="<?= $payment['payment_method'] ?>"
                                    data-reference="<?= $payment['reference_number'] ?? '' ?>">
                                Payment #<?= $payment['id'] ?> - <?= htmlspecialchars($payment['contact_name']) ?> - ₱<?= number_format($payment['amount'], 2) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Receipt Date</label>
                    <input type="date" name="receipt_date" class="form-input" value="<?= date('Y-m-d') ?>" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-input" rows="3" placeholder="Optional notes for the receipt"></textarea>
                </div>
                
                <!-- Preview Section -->
                <div id="receipt-preview-section" class="mt-4 p-4 border border-gray-200 rounded hidden">
                    <h3 class="font-bold mb-2">Receipt Preview</h3>
                    <div class="receipt-preview">
                        <div class="receipt-header">
                            <h1 class="text-xl font-bold">PAYMENT RECEIPT</h1>
                            <div id="preview-receipt-number" class="font-semibold">Receipt No: RCP-<?= date('Ymd') ?>-XXXX</div>
                        </div>
                        <div class="receipt-details">
                            <div><span class="font-semibold">Date:</span> <span id="preview-date"><?= date('F j, Y') ?></span></div>
                            <div class="mt-2"><span class="font-semibold">Received From:</span> <span id="preview-contact">-</span></div>
                        </div>
                        <table class="receipt-table">
                            <thead>
                                <tr>
                                    <th>Description</th>
                                    <th>Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td id="preview-description">Payment</td>
                                    <td id="preview-amount">₱0.00</td>
                                </tr>
                            </tbody>
                        </table>
                        <div class="receipt-details">
                            <div class="font-semibold">Total Amount: <span id="preview-total">₱0.00</span></div>
                            <div><span class="font-semibold">Payment Method:</span> <span id="preview-method">-</span></div>
                            <div><span class="font-semibold">Reference No:</span> <span id="preview-reference">-</span></div>
                        </div>
                        <div class="receipt-footer">
                            <p>Thank you for your payment!</p>
                        </div>
                    </div>
                </div>
                
                <div class="flex space-x-4 mt-6">
                    <button type="button" class="btn btn-secondary flex-1 close-modal">Cancel</button>
                    <button type="submit" class="btn btn-primary flex-1">Generate Receipt</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Modal for user profile -->
    <div id="profile-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4">User Profile</h2>
            <div class="flex items-center mb-6">
                <i class="fa-solid fa-user text-[40px] bg-primary-green text-white px-3 py-3 rounded-full"></i>
                <div class="ml-4">
                    <h3 class="text-lg font-bold" id="profile-name"><?= htmlspecialchars($user['name']) ?></h3>
                    <p class="text-gray-500"><?= ucfirst(htmlspecialchars($user['role'])) ?></p>
                </div>
            </div>
            <div class="space-y-4">
                <div>
                    <h4 class="font-medium mb-2">Account Settings</h4>
                    <button class="btn btn-secondary w-full mb-2">Edit Profile</button>
                    <button class="btn btn-secondary w-full mb-2">Change Password</button>
                </div>
                <div>
                    <h4 class="font-medium mb-2">System</h4>
                    <button class="btn btn-secondary w-full mb-2">Preferences</button>
                    <button class="btn btn-secondary w-full" id="logout-btn">Logout</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal for notifications -->
    <div id="notification-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4">Notifications</h2>
            <div id="notification-list">
                <!-- Notifications will be loaded here -->
                <div class="text-center text-gray-500 py-4">No new notifications</div>
            </div>
        </div>
    </div>

    <!-- Page Container -->
    <div class="page-container">
        <!-- Sidebar -->
        <div id="sidebar" class="w-64 flex flex-col fixed md:relative">
            <div class="sidebar-content">
                <div class="p-6 bg-sidebar-green">
                    <div class="flex justify-between items-center">
                        <h1 class="text-xl font-bold text-white flex items-center">
                            <i class='bx bx-wallet-alt text-white mr-2'></i>
                            Dashboard
                        </h1>
                        <button id="close-sidebar" class="text-white">
                            <i class='bx bx-x text-2xl'></i>
                        </button>
                    </div>
                    <p class="text-xs text-white/90 mt-1">Microfinancial Management System</p>
                </div>
                
                <!-- Navigation -->
                <div class="flex-1 overflow-y-auto px-2 py-4">
                    <div class="space-y-4">
                        <!-- Main Menu Item -->
                        <a href="dashboard8.php" class="sidebar-item py-3 px-4 rounded-lg cursor-pointer mx-2 flex items-center hover:bg-hover-state transition-colors duration-200">
                            <i class='bx bx-home text-white mr-3 text-lg'></i>
                            <span class="text-sm font-medium text-white">FINANCIAL</span>
                        </a>
                     
                        <!-- Disbursement Section -->
                        <div class="py-1 mx-2">
                            <div class="flex items-center justify-between sidebar-category py-3 px-3 rounded cursor-pointer hover:bg-hover-state transition-colors duration-200" data-category="disbursement">
                                <h3 class="text-xs font-semibold text-white uppercase tracking-wider">Disbursement</h3>
                                <i class='bx bx-chevron-down text-white text-sm category-arrow transition-transform duration-200' data-category="disbursement"></i>
                            </div>
                            <div class="submenu mt-1" id="disbursement-submenu">
                                <a href="disbursement_request.php" class="submenu-item transition-colors duration-200">Disbursement Request</a>
                                <a href="pending_disbursements.php" class="submenu-item transition-colors duration-200">Pending Disbursements</a>
                                <a href="approved_disbursements.php" class="submenu-item transition-colors duration-200">Approved Disbursements</a>
                                <a href="rejected_disbursements.php" class="submenu-item transition-colors duration-200">Rejected Disbursements</a>
                                <a href="disbursement_reports.php" class="submenu-item transition-colors duration-200">Disbursement Reports</a>
                            </div>
                        </div>
                        
                        <!-- General Ledger Section -->
                        <div class="py-1 mx-2">
                            <div class="flex items-center justify-between sidebar-category py-3 px-3 rounded cursor-pointer hover:bg-hover-state transition-colors duration-200" data-category="ledger">
                                <h3 class="text-xs font-semibold text-white uppercase tracking-wider">General Ledger</h3>
                                <i class='bx bx-chevron-down text-white text-sm category-arrow transition-transform duration-200' data-category="ledger"></i>
                            </div>
                            <div class="submenu mt-1" id="ledger-submenu">
                                <a href="chart_of_accounts.php" class="submenu-item transition-colors duration-200">Chart of Accounts</a>
                                <a href="journal_entry.php" class="submenu-item transition-colors duration-200">Journal Entry</a>
                                <a href="ledger_table.php" class="submenu-item transition-colors duration-200">Ledger Table</a>

                            </div>
                        </div>
                        
                        <!-- AP/AR Section -->
                        <div class="py-1 mx-2">
                            <div class="flex items-center justify-between sidebar-category py-3 px-3 rounded cursor-pointer hover:bg-hover-state transition-colors duration-200" data-category="ap-ar">
                                <h3 class="text-xs font-semibold text-white uppercase tracking-wider">AP/AR</h3>
                                <i class='bx bx-chevron-down text-white text-sm category-arrow transition-transform duration-200' data-category="ap-ar"></i>
                            </div>
                            <div class="submenu mt-1" id="ap-ar-submenu">
                                <a href="vendors_customers.php" class="submenu-item transition-colors duration-200">Vendors/Customers</a>
                                <a href="invoices.php" class="submenu-item transition-colors duration-200">Invoices</a>
                                <a href="payment_entry.php" class="submenu-item transition-colors duration-200">Payment Entry</a>
                                <a href="aging_reports.php" class="submenu-item transition-colors duration-200">Aging Reports</a>
                            </div>
                        </div>
                   
                        <!-- Collection Section -->
                        <div class="py-1 mx-2">
                            <div class="flex items-center justify-between sidebar-category py-3 px-3 rounded cursor-pointer hover:bg-hover-state transition-colors duration-200" data-category="collection">
                                <h3 class="text-xs font-semibold text-white uppercase tracking-wider">Collection</h3>
                                <i class='bx bx-chevron-down text-white text-sm category-arrow transition-transform duration-200' data-category="collection"></i>
                            </div>
                            <div class="submenu mt-1 active" id="collection-submenu">
                                <a href="payment_entry_collection.php" class="submenu-item transition-colors duration-200">Payment Entry</a>
                                <a href="receipt_generation.php" class="submenu-item active transition-colors duration-200">Receipt Generation</a>
                                <a href="collection_dashboard.php" class="submenu-item transition-colors duration-200">Collection Dashboard</a>
                                <a href="outstanding_balances.php" class="submenu-item transition-colors duration-200">Outstanding Balances</a>
                                <a href="collection_reports.php" class="submenu-item transition-colors duration-200">Collection Reports</a>
                            </div>
                        </div>

                    <!-- Budget Section -->
        <div class="py-1 mx-2">
            <div class="flex items-center justify-between sidebar-category py-3 px-3 rounded cursor-pointer hover:bg-hover-state transition-colors duration-200" data-category="budget">
                <h3 class="text-xs font-semibold text-white uppercase tracking-wider">Budget Management</h3>
                <i class='bx bx-chevron-down text-white text-sm category-arrow transition-transform duration-200' data-category="budget"></i>
            </div>
            <div class="submenu mt-1" id="budget-submenu">
                <a href="budget_proposal.php" class="submenu-item transition-colors duration-200">Budget Proposal</a>
                <a href="approval_workflow.php" class="submenu-item transition-colors duration-200">Approval Workflow</a>
                <a href="budget_vs_actual.php" class="submenu-item transition-colors duration-200">Budget vs Actual</a>
                <a href="budget_reports.php" class="submenu-item transition-colors duration-200">Budget Reports</a>
            </div>
        </div>
    </div>
</div>
                
                <!-- Footer inside sidebar -->
                <div class="p-4 text-center text-xs text-white/80 border-t border-white/10 mt-auto">
                    <p>© 2025 Financial Dashboard. All rights reserved.</p>
                </div>
            </div>
        </div>
        
        <!-- Main Content -->
        <div id="main-content" class="flex-1 overflow-y-auto flex flex-col">
            <!-- Header -->
            <div class="bg-primary-green text-white p-4 flex justify-between items-center">
                <div class="flex items-center">
                    <button id="hamburger-btn" class="mr-4">
                        <div class="hamburger-line"></div>
                        <div class="hamburger-line"></div>
                        <div class="hamburger-line"></div>
                    </button>
                    <div>
                        <h1 class="text-2xl font-bold text-white">Receipt Generation</h1>
                        <p class="text-sm text-white/90">Generate and manage payment receipts</p>
                    </div>
                </div>
                <div class="flex items-center space-x-1">
                    <button id="notification-btn" class="relative p-2 transition duration-200 focus:outline-none">
                        <i class="fa-solid fa-bell text-xl text-white"></i>
                        <span class="absolute -top-1 -right-1 bg-red-500 text-white rounded-full w-5 h-5 text-xs flex items-center justify-center hidden" id="notification-badge">3</span>
                    </button>
                    <div id="profile-btn" class="flex items-center space-x-2 cursor-pointer px-3 py-2 transition duration-200 hover:bg-green-600 rounded">
                        <i class="fa-solid fa-user text-[18px] bg-white text-primary-green px-2.5 py-2 rounded-full"></i>
                        <span class="text-white font-medium"><?= htmlspecialchars($user['name']) ?></span>
                        <i class="fa-solid fa-chevron-down text-sm text-white"></i>
                    </div>
                </div>
            </div>
            
            <div class="p-6 flex-1">
                <?php if ($success_message): ?>
                    <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                        <?= htmlspecialchars($success_message) ?>
                    </div>
                <?php endif; ?>
                
                <?php if ($error_message): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?= htmlspecialchars($error_message) ?>
                    </div>
                <?php endif; ?>
                
                <!-- Action Buttons -->
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-2xl font-bold text-dark-text">Receipt Management</h2>
                    <button id="generate-receipt-btn" class="btn btn-primary">
                        <i class="fa-solid fa-receipt mr-2"></i>Generate New Receipt
                    </button>
                </div>
                
                <!-- Tabs -->
                <div class="tab-container">
                    <div class="tab active" data-tab="receipts">All Receipts</div>
                    <div class="tab" data-tab="generate">Generate Receipt</div>
                    <?php if ($generated_receipt_id): ?>
                        <div class="tab" data-tab="preview">Preview Receipt</div>
                    <?php endif; ?>
                </div>
                
                <!-- Tab Contents -->
                <div class="tab-content active" id="receipts-tab">
                    <div class="bg-white rounded-lg shadow-sm overflow-hidden">
                        <div class="p-4">
                            <h3 class="text-lg font-semibold mb-4">Recent Receipts</h3>
                            
                            <?php if (empty($receipts)): ?>
                                <div class="text-center py-8 text-gray-500">
                                    <i class="fa-solid fa-receipt text-4xl mb-4"></i>
                                    <p>No receipts found</p>
                                </div>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="data-table">
                                        <thead>
                                            <tr>
                                                <th>Receipt No</th>
                                                <th>Date</th>
                                                <th>Customer</th>
                                                <th>Amount</th>
                                                <th>Payment Method</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($receipts as $receipt): ?>
                                                <tr>
                                                    <td class="font-medium"><?= htmlspecialchars($receipt['receipt_number']) ?></td>
                                                    <td><?= date('M j, Y', strtotime($receipt['receipt_date'])) ?></td>
                                                    <td><?= htmlspecialchars($receipt['contact_name']) ?></td>
                                                    <td>₱<?= number_format($receipt['amount'], 2) ?></td>
                                                    <td><?= htmlspecialchars($receipt['payment_method']) ?></td>
                                                    <td>
                                                        <button class="action-btn download" data-receipt-id="<?= $receipt['id'] ?>">
                                                            <i class="fa-solid fa-download mr-1"></i>Download
                                                        </button>
                                                        <button class="action-btn view" data-receipt-id="<?= $receipt['id'] ?>">
                                                            <i class="fa-solid fa-eye mr-1"></i>View
                                                        </button>
                                                        <form method="POST" style="display: inline;">
                                                            <input type="hidden" name="action" value="send_receipt">
                                                            <input type="hidden" name="receipt_id" value="<?= $receipt['id'] ?>">
                                                            <button type="submit" class="action-btn edit">
                                                                <i class="fa-solid fa-paper-plane mr-1"></i>Send
                                                            </button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
                <div class="tab-content" id="generate-tab">
                    <div class="bg-white rounded-lg shadow-sm p-6">
                        <h3 class="text-lg font-semibold mb-4">Generate New Receipt</h3>
                        <p class="text-gray-600 mb-6">Select a completed payment to generate a receipt.</p>
                        
                        <?php if (empty($payments)): ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fa-solid fa-check-circle text-4xl mb-4"></i>
                                <p>No payments available for receipt generation</p>
                                <p class="text-sm mt-2">All completed payments already have receipts</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Payment ID</th>
                                            <th>Date</th>
                                            <th>Customer</th>
                                            <th>Amount</th>
                                            <th>Payment Method</th>
                                            <th>Reference</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($payments as $payment): ?>
                                            <tr>
                                                <td class="font-medium">#<?= $payment['id'] ?></td>
                                                <td><?= date('M j, Y', strtotime($payment['payment_date'])) ?></td>
                                                <td><?= htmlspecialchars($payment['contact_name']) ?></td>
                                                <td>₱<?= number_format($payment['amount'], 2) ?></td>
                                                <td><?= htmlspecialchars($payment['payment_method']) ?></td>
                                                <td><?= htmlspecialchars($payment['reference_number'] ?? 'N/A') ?></td>
                                                <td>
                                                    <button class="action-btn edit generate-payment-receipt" data-payment-id="<?= $payment['id'] ?>">
                                                        <i class="fa-solid fa-receipt mr-1"></i>Generate Receipt
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <?php if ($generated_receipt_id): ?>
                    <div class="tab-content" id="preview-tab">
                        <div class="bg-white rounded-lg shadow-sm p-6">
                            <h3 class="text-lg font-semibold mb-4">Receipt Generated Successfully</h3>
                            <p class="text-gray-600 mb-6">Your receipt has been generated. You can download or send it to the customer.</p>
                            
                            <div class="flex space-x-4">
                                <a href="receipt_generation.php?download=<?= $generated_receipt_id ?>" class="btn btn-primary">
                                    <i class="fa-solid fa-download mr-2"></i>Download PDF
                                </a>
                                <form method="POST">
                                    <input type="hidden" name="action" value="send_receipt">
                                    <input type="hidden" name="receipt_id" value="<?= $generated_receipt_id ?>">
                                    <button type="submit" class="btn btn-secondary">
                                        <i class="fa-solid fa-paper-plane mr-2"></i>Send to Customer
                                    </button>
                                </form>
                                <a href="receipt_generation.php" class="btn btn-secondary">
                                    <i class="fa-solid fa-list mr-2"></i>View All Receipts
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            
            <!-- Footer -->
            <footer class="main-footer">
                <div class="text-center">
                    <p class="text-sm">© 2025 Financial Dashboard. All rights reserved.</p>
                    <p class="text-xs mt-1 opacity-80">Powered by Microfinancial Management System</p>
                </div>
            </footer>
        </div>
    </div>

    <script>
        // Sidebar functionality
        document.addEventListener('DOMContentLoaded', function() {
            const hamburgerBtn = document.getElementById('hamburger-btn');
            const closeSidebar = document.getElementById('close-sidebar');
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('overlay');
            const mainContent = document.getElementById('main-content');

            function toggleSidebar() {
                if (window.innerWidth < 769) {
                    sidebar.classList.toggle('active');
                    overlay.classList.toggle('active');
                } else {
                    sidebar.classList.toggle('hidden');
                    mainContent.classList.toggle('full-width');
                }
            }

            if (hamburgerBtn) {
                hamburgerBtn.addEventListener('click', toggleSidebar);
            }

            if (closeSidebar) {
                closeSidebar.addEventListener('click', function() {
                    if (window.innerWidth < 769) {
                        sidebar.classList.remove('active');
                        overlay.classList.remove('active');
                    } else {
                        sidebar.classList.add('hidden');
                        mainContent.classList.add('full-width');
                    }
                });
            }

            if (overlay) {
                overlay.addEventListener('click', function() {
                    if (window.innerWidth < 769) {
                        sidebar.classList.remove('active');
                        overlay.classList.remove('active');
                    }
                });
            }

            // Sidebar submenu functionality
            const categoryToggles = document.querySelectorAll('.sidebar-category');
            categoryToggles.forEach(toggle => {
                toggle.addEventListener('click', function() {
                    const category = this.getAttribute('data-category');
                    const submenu = document.getElementById(`${category}-submenu`);
                    const arrow = document.querySelector(`.category-arrow[data-category="${category}"]`);
                    
                    submenu.classList.toggle('active');
                    arrow.classList.toggle('rotate-180');
                });
            });

            // Modal functionality
            const receivePaymentBtn = document.getElementById('generate-receipt-btn');
            const receivePaymentModal = document.getElementById('generate-receipt-modal');
            const notificationBtn = document.getElementById('notification-btn');
            const notificationModal = document.getElementById('notification-modal');
            const profileBtn = document.getElementById('profile-btn');
            const profileModal = document.getElementById('profile-modal');
            const closeButtons = document.querySelectorAll('.close-modal');
            const logoutBtn = document.getElementById('logout-btn');
            
            if (receivePaymentBtn) {
                receivePaymentBtn.addEventListener('click', function() {
                    receivePaymentModal.style.display = 'block';
                });
            }
            
            if (notificationBtn && notificationModal) {
                notificationBtn.addEventListener('click', function() {
                    notificationModal.style.display = 'block';
                    loadNotifications();
                });
            }
            
            if (profileBtn && profileModal) {
                profileBtn.addEventListener('click', function() {
                    profileModal.style.display = 'block';
                });
            }
            
            closeButtons.forEach(button => {
                button.addEventListener('click', function() {
                    receivePaymentModal.style.display = 'none';
                    notificationModal.style.display = 'none';
                    profileModal.style.display = 'none';
                });
            });
            
            window.addEventListener('click', function(event) {
                if (event.target === receivePaymentModal) {
                    receivePaymentModal.style.display = 'none';
                }
                if (event.target === notificationModal) {
                    notificationModal.style.display = 'none';
                }
                if (event.target === profileModal) {
                    profileModal.style.display = 'none';
                }
            });

            // Function to load notifications
            function loadNotifications() {
                const notifications = <?php echo json_encode($notifications); ?>;
                const notificationList = document.getElementById('notification-list');
                const notificationBadge = document.getElementById('notification-badge');
                
                // Update notification badge
                if (notificationBadge) {
                    const unreadCount = <?php echo count($unread_notifications); ?>;
                    if (unreadCount > 0) {
                        notificationBadge.textContent = unreadCount > 9 ? '9+' : unreadCount;
                        notificationBadge.classList.remove('hidden');
                    } else {
                        notificationBadge.classList.add('hidden');
                    }
                }
                
                // Update notification list in modal
                if (notificationList) {
                    notificationList.innerHTML = '';
                    
                    if (notifications.length === 0) {
                        notificationList.innerHTML = '<div class="text-center text-gray-500 py-4">No new notifications</div>';
                    } else {
                        notifications.forEach(notification => {
                            const notificationEl = document.createElement('div');
                            notificationEl.className = 'p-3 border-b border-gray-200';
                            notificationEl.innerHTML = `
                                <div class="font-medium">${notification.message || 'Notification'}</div>
                                <div class="text-sm text-gray-500 mt-1">${new Date(notification.created_at).toLocaleDateString()}</div>
                            `;
                            notificationList.appendChild(notificationEl);
                        });
                    }
                }
            }
            
            // Load notifications on page load
            loadNotifications();

            // Logout functionality
            if (logoutBtn) {
                logoutBtn.addEventListener('click', function() {
                    if (confirm('Are you sure you want to logout?')) {
                        window.location.href = '?logout=true';
                    }
                });
            }

            // Tab functionality
            const tabs = document.querySelectorAll('.tab');
            tabs.forEach(tab => {
                tab.addEventListener('click', function() {
                    const tabId = this.getAttribute('data-tab');
                    
                    // Remove active class from all tabs and tab contents
                    tabs.forEach(t => t.classList.remove('active'));
                    document.querySelectorAll('.tab-content').forEach(content => content.classList.remove('active'));
                    
                    // Add active class to clicked tab and corresponding content
                    this.classList.add('active');
                    const tabContent = document.getElementById(`${tabId}-tab`);
                    if (tabContent) {
                        tabContent.classList.add('active');
                    }
                });
            });

            // Generate receipt from payment table
            document.querySelectorAll('.generate-payment-receipt').forEach(button => {
                button.addEventListener('click', function() {
                    const paymentId = this.getAttribute('data-payment-id');
                    const paymentSelect = document.getElementById('payment-select');
                    
                    // Set the payment in the select
                    paymentSelect.value = paymentId;
                    
                    // Trigger change to update preview
                    paymentSelect.dispatchEvent(new Event('change'));
                    
                    // Open the modal
                    document.getElementById('generate-receipt-modal').style.display = 'block';
                });
            });
            
            // Update receipt preview when payment is selected
            document.getElementById('payment-select').addEventListener('change', function() {
                const selectedOption = this.options[this.selectedIndex];
                const previewSection = document.getElementById('receipt-preview-section');
                
                if (this.value) {
                    // Show preview section
                    previewSection.classList.remove('hidden');
                    
                    // Update preview content
                    document.getElementById('preview-contact').textContent = selectedOption.getAttribute('data-contact');
                    document.getElementById('preview-amount').textContent = '₱' + parseFloat(selectedOption.getAttribute('data-amount')).toFixed(2);
                    document.getElementById('preview-total').textContent = '₱' + parseFloat(selectedOption.getAttribute('data-amount')).toFixed(2);
                    document.getElementById('preview-method').textContent = selectedOption.getAttribute('data-method');
                    document.getElementById('preview-reference').textContent = selectedOption.getAttribute('data-reference') || 'N/A';
                    
                    // Update receipt date preview
                    const receiptDateInput = document.querySelector('input[name="receipt_date"]');
                    const receiptDate = new Date(receiptDateInput.value);
                    document.getElementById('preview-date').textContent = receiptDate.toLocaleDateString('en-US', { 
                        year: 'numeric', 
                        month: 'long', 
                        day: 'numeric' 
                    });
                } else {
                    // Hide preview section if no payment selected
                    previewSection.classList.add('hidden');
                }
            });
            
            // Update receipt date preview when date changes
            document.querySelector('input[name="receipt_date"]').addEventListener('change', function() {
                if (document.getElementById('payment-select').value) {
                    document.getElementById('payment-select').dispatchEvent(new Event('change'));
                }
            });
            
            // Download receipt functionality
            document.querySelectorAll('.action-btn.download').forEach(button => {
                button.addEventListener('click', function() {
                    const receiptId = this.getAttribute('data-receipt-id');
                    window.location.href = 'receipt_generation.php?download=' + receiptId;
                });
            });
            
            // View receipt functionality
            document.querySelectorAll('.action-btn.view').forEach(button => {
                button.addEventListener('click', function() {
                    const receiptId = this.getAttribute('data-receipt-id');
                    // For now, just download the receipt. In a real app, you might show a preview modal
                    window.location.href = 'receipt_generation.php?download=' + receiptId;
                });
            });
        });
    </script>
</body>
</html>