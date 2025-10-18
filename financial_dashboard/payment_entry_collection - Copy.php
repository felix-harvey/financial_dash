<?php
declare(strict_types=1);
session_start();

// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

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
$payments = [];
$customers = [];
$invoices = [];

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'create_payment') {
            // Validate required fields
            $required = ['contact_id', 'payment_date', 'amount', 'payment_method'];
            foreach ($required as $field) {
                if (empty($_POST[$field])) {
                    throw new Exception("Missing required field: $field");
                }
            }
            
            // Validate amount
            $amount = floatval($_POST['amount']);
            if ($amount <= 0) {
                throw new Exception("Amount must be greater than 0");
            }
            
            // Insert payment into database
            $stmt = $db->prepare("
                INSERT INTO payments (contact_id, invoice_id, payment_date, amount, payment_method, reference_number, status, type, created_by) 
                VALUES (?, ?, ?, ?, ?, ?, 'Completed', 'Receive', ?)
            ");
            
            $invoice_id = !empty($_POST['invoice_id']) ? $_POST['invoice_id'] : null;
            
            $stmt->execute([
                $_POST['contact_id'],
                $invoice_id,
                $_POST['payment_date'],
                $amount,
                $_POST['payment_method'],
                $_POST['reference_number'] ?? null,
                $user_id
            ]);
            
            $payment_id = $db->lastInsertId();
            
            // If invoice is specified, update invoice status
            if (!empty($_POST['invoice_id'])) {
                $updateInvoice = $db->prepare("UPDATE invoices SET status = 'Paid' WHERE id = ?");
                $updateInvoice->execute([$_POST['invoice_id']]);
                
                // Create notification
                $getInvoice = $db->prepare("SELECT invoice_number FROM invoices WHERE id = ?");
                $getInvoice->execute([$_POST['invoice_id']]);
                $invoice = $getInvoice->fetch();
                
                $notification = $db->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                $notification->execute([
                    $user_id,
                    "Payment received for invoice " . ($invoice['invoice_number'] ?? '') . " - ₱" . number_format($amount, 2)
                ]);
            } else {
                // Create notification for general payment
                $getContact = $db->prepare("SELECT name FROM contacts WHERE id = ?");
                $getContact->execute([$_POST['contact_id']]);
                $contact = $getContact->fetch();
                
                $notification = $db->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                $notification->execute([
                    $user_id,
                    "Payment received from " . ($contact['name'] ?? 'customer') . " - ₱" . number_format($amount, 2)
                ]);
            }
            
            $_SESSION['success_message'] = "Payment recorded successfully! Payment ID: " . $payment_id;
            
        } elseif ($_POST['action'] === 'send_reminder') {
            // Send reminder logic
            $contact_id = $_POST['contact_id'];
            $getContact = $db->prepare("SELECT name, email FROM contacts WHERE id = ?");
            $getContact->execute([$contact_id]);
            $contact = $getContact->fetch();
            
            // Create notification
            $notification = $db->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            $notification->execute([
                $user_id,
                "Payment reminder sent to " . ($contact['name'] ?? 'customer')
            ]);
            
            $_SESSION['success_message'] = "Payment reminder sent to " . ($contact['name'] ?? 'customer') . "!";
            
        } elseif ($_POST['action'] === 'update_payment_status') {
            // Update payment status
            $payment_id = $_POST['payment_id'];
            $status = $_POST['status'];
            
            $valid_statuses = ['Completed', 'Processing', 'Failed', 'Pending'];
            if (!in_array($status, $valid_statuses)) {
                throw new Exception("Invalid status");
            }
            
            $stmt = $db->prepare("UPDATE payments SET status = ? WHERE id = ?");
            $stmt->execute([$status, $payment_id]);
            
            $_SESSION['success_message'] = "Payment status updated successfully!";
        }
    } catch (Exception $e) {
        $_SESSION['error_message'] = "Error: " . $e->getMessage();
    }
    header("Location: payment_entry_collection.php");
    exit;
}

// Handle GET actions (like delete)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    try {
        if ($_GET['action'] === 'delete_payment' && isset($_GET['id'])) {
            $payment_id = (int)$_GET['id'];
            
            // Check if payment exists and get details for potential invoice rollback
            $getPayment = $db->prepare("SELECT invoice_id FROM payments WHERE id = ?");
            $getPayment->execute([$payment_id]);
            $payment = $getPayment->fetch();
            
            if ($payment) {
                // If payment was linked to an invoice, revert invoice status
                if (!empty($payment['invoice_id'])) {
                    $updateInvoice = $db->prepare("UPDATE invoices SET status = 'Pending' WHERE id = ?");
                    $updateInvoice->execute([$payment['invoice_id']]);
                }
                
                // Delete the payment
                $deletePayment = $db->prepare("DELETE FROM payments WHERE id = ?");
                $deletePayment->execute([$payment_id]);
                
                $_SESSION['success_message'] = "Payment deleted successfully!";
            }
        } elseif ($_GET['action'] === 'mark_notification_read' && isset($_GET['notification_id'])) {
            $notification_id = (int)$_GET['notification_id'];
            $updateNotification = $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ?");
            $updateNotification->execute([$notification_id]);
            header("Location: payment_entry_collection.php");
            exit;
        }
    } catch (Exception $e) {
        $_SESSION['error_message'] = "Error: " . $e->getMessage();
    }
    header("Location: payment_entry_collection.php");
    exit;
}

// Get messages
$success_message = $_SESSION['success_message'] ?? '';
$error_message = $_SESSION['error_message'] ?? '';
unset($_SESSION['success_message'], $_SESSION['error_message']);

// Fetch data from database
try {
    // Fetch payments
    $payments_stmt = $db->query("
        SELECT p.*, c.name as contact_name, i.invoice_number 
        FROM payments p 
        LEFT JOIN contacts c ON p.contact_id = c.id 
        LEFT JOIN invoices i ON p.invoice_id = i.id 
        WHERE p.type = 'Receive' 
        ORDER BY p.payment_date DESC, p.created_at DESC
        LIMIT 100
    ");
    $payments = $payments_stmt->fetchAll();
    
    // Fetch customers
    $customers_stmt = $db->query("SELECT id, name FROM contacts WHERE type = 'Customer' ORDER BY name");
    $customers = $customers_stmt->fetchAll();
    
    // Fetch pending invoices
    $invoices_stmt = $db->query("
        SELECT i.*, c.name as contact_name 
        FROM invoices i 
        JOIN contacts c ON i.contact_id = c.id 
        WHERE i.status IN ('Pending', 'Overdue') 
        ORDER BY 
            CASE WHEN i.status = 'Overdue' THEN 0 ELSE 1 END,
            i.due_date ASC
    ");
    $invoices = $invoices_stmt->fetchAll();
    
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

// Function to mask numbers with asterisks
function maskNumber($number, $masked = true) {
    if (!$masked) {
        return number_format($number, 0); // Remove decimal places
    }
    
    $numberStr = (string)$number;
    $parts = explode('.', $numberStr);
    $integerPart = $parts[0];
    
    // Mask the integer part
    return str_repeat('*', strlen($integerPart));
}

// Calculate totals for stats
$total_collected = array_sum(array_column($payments, 'amount'));
$pending_invoices_count = count($invoices);
$overdue_count = count(array_filter($invoices, fn($inv) => $inv['status'] === 'Overdue'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Entry - Collection | Financial Dashboard</title>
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
        .status-failed {
            background-color: rgba(239, 68, 68, 0.1);
            color: #EF4444;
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
        
        .action-btn.delete {
            background-color: #FEF2F2;
            color: #DC2626;
            border: 1px solid #DC2626;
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

        /* New styles for number masking */
        .amount-masked {
            font-family: monospace;
            letter-spacing: 2px;
        }
        
        .toggle-visibility-btn {
            background-color: #2f855A;
            color: white;
            border: none;
            padding: 0.5rem;
            border-radius: 0.375rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
        }
        
        .toggle-visibility-btn:hover {
            background-color: #28644c;
        }
    </style>
</head>
<body class="bg-gray-bg">
    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>
    
    <!-- Modal for Receive Payment -->
    <div id="receive-payment-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4">Receive Payment</h2>
            <form id="receive-payment-form" method="POST">
                <input type="hidden" name="action" value="create_payment">
                
                <div class="form-group">
                    <label class="form-label">Customer</label>
                    <select name="contact_id" class="form-input" required>
                        <option value="">Select Customer</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?= $customer['id'] ?>"><?= htmlspecialchars($customer['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Invoice</label>
                    <select name="invoice_id" class="form-input" id="invoice-select">
                        <option value="">Select Invoice (Optional)</option>
                        <?php foreach ($invoices as $invoice): ?>
                            <option value="<?= $invoice['id'] ?>" data-amount="<?= $invoice['amount'] ?>">
                                <?= htmlspecialchars($invoice['invoice_number']) ?> - ₱<?= number_format($invoice['amount'], 2) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Payment Date</label>
                    <input type="date" name="payment_date" class="form-input" value="<?= date('Y-m-d') ?>" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Amount</label>
                    <input type="number" name="amount" id="amount-input" class="form-input" step="0.01" min="0" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Payment Method</label>
                    <select name="payment_method" class="form-input" required>
                        <option value="Cash">Cash</option>
                        <option value="Check">Check</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Credit Card">Credit Card</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Reference Number</label>
                    <input type="text" name="reference_number" class="form-input" placeholder="Optional reference number">
                </div>
                
                <div class="flex space-x-4 mt-6">
                    <button type="button" class="btn btn-secondary flex-1 close-modal">Cancel</button>
                    <button type="submit" class="btn btn-primary flex-1">Record Payment</button>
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
                <div class="text-center text-gray-500 py-4">Loading notifications...</div>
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
                                <a href="payment_entry_collection.php" class="submenu-item active transition-colors duration-200">Payment Entry</a>
                                <a href="receipt_generation.php" class="submenu-item transition-colors duration-200">Receipt Generation</a>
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
                        <h1 class="text-2xl font-bold text-white">Payment Entry - Collection</h1>
                        <p class="text-sm text-white/90">Manage customer payments and collections</p>
                    </div>
                </div>
                <div class="flex items-center space-x-1">
                    <button class="toggle-visibility-btn" id="toggle-visibility" title="Toggle number visibility">
                        <i class="fa-solid fa-eye-slash" id="visibility-icon"></i>
                    </button>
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
                
                <!-- Quick Stats -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
                    <div class="bg-white rounded-xl p-6 card-shadow">
                        <div class="flex items-center">
                            <div class="p-3 rounded-full bg-green-100 mr-4">
                                <i class='bx bx-money text-green-600 text-2xl'></i>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Total Collected</p>
                                <p class="text-2xl font-bold text-dark-text amount-masked" data-amount="<?= $total_collected ?>">
                                    ₱<?= maskNumber($total_collected) ?>
                                </p>
                            </div>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl p-6 card-shadow">
                        <div class="flex items-center">
                            <div class="p-3 rounded-full bg-blue-100 mr-4">
                                <i class='bx bx-receipt text-blue-600 text-2xl'></i>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Pending Invoices</p>
                                <p class="text-2xl font-bold text-dark-text"><?= $pending_invoices_count ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl p-6 card-shadow">
                        <div class="flex items-center">
                            <div class="p-3 rounded-full bg-yellow-100 mr-4">
                                <i class='bx bx-calendar-exclamation text-yellow-600 text-2xl'></i>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Overdue</p>
                                <p class="text-2xl font-bold text-dark-text"><?= $overdue_count ?></p>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-2xl font-bold text-dark-text">Payment Collection</h2>
                    <button id="receive-payment-btn" class="btn btn-primary">
                        <i class='bx bx-plus mr-2'></i>Receive Payment
                    </button>
                </div>
                
                <!-- Tabs Container -->
                <div class="bg-white rounded-xl p-6 card-shadow mb-6">
                    <div class="tab-container">
                        <div class="tab active" data-tab="payments">Payment Records</div>
                        <div class="tab" data-tab="invoices">Pending Invoices</div>
                    </div>
                    
                    <!-- Payment Records Tab -->
                    <div class="tab-content active" id="payments-tab">
                        <div class="overflow-x-auto">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Payment ID</th>
                                        <th>Customer</th>
                                        <th>Invoice</th>
                                        <th>Date</th>
                                        <th>Amount</th>
                                        <th>Method</th>
                                        <th>Reference</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($payments)): ?>
                                        <tr>
                                            <td colspan="9" class="text-center py-4 text-gray-500">No payment records found</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($payments as $payment): ?>
                                            <tr>
                                                <td class="font-medium">#<?= $payment['id'] ?? 'N/A' ?></td>
                                                <td><?= htmlspecialchars($payment['contact_name'] ?? 'N/A') ?></td>
                                                <td><?= $payment['invoice_number'] ?? 'N/A' ?></td>
                                                <td><?= $payment['payment_date'] ?? 'N/A' ?></td>
                                                <td class="font-semibold amount-masked" data-amount="<?= $payment['amount'] ?? 0 ?>">
                                                    ₱<?= maskNumber($payment['amount'] ?? 0) ?>
                                                </td>
                                                <td><?= $payment['payment_method'] ?? 'N/A' ?></td>
                                                <td><?= $payment['reference_number'] ?? '-' ?></td>
                                                <td>
                                                    <?php
                                                    $status = $payment['status'] ?? 'Completed';
                                                    $statusClass = match($status) {
                                                        'Completed' => 'status-completed',
                                                        'Processing' => 'status-processing',
                                                        'Failed' => 'status-failed',
                                                        'Pending' => 'status-pending',
                                                        default => 'status-pending'
                                                    };
                                                    ?>
                                                    <span class="status-badge <?= $statusClass ?>"><?= $status ?></span>
                                                </td>
                                                <td>
                                                    <button class="action-btn view" onclick="viewPaymentDetails(<?= $payment['id'] ?>)">View</button>
                                                    <button class="action-btn edit edit-payment" data-payment-id="<?= $payment['id'] ?>">Edit</button>
                                                    <button class="action-btn delete delete-payment" data-payment-id="<?= $payment['id'] ?>">Delete</button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                    <!-- Pending Invoices Tab -->
                    <div class="tab-content" id="invoices-tab">
                        <div class="overflow-x-auto">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Invoice #</th>
                                        <th>Customer</th>
                                        <th>Issue Date</th>
                                        <th>Due Date</th>
                                        <th>Amount</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($invoices)): ?>
                                        <tr>
                                            <td colspan="7" class="text-center py-4 text-gray-500">No pending invoices found</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($invoices as $invoice): ?>
                                            <tr>
                                                <td class="font-medium"><?= $invoice['invoice_number'] ?? 'N/A' ?></td>
                                                <td><?= htmlspecialchars($invoice['contact_name'] ?? 'N/A') ?></td>
                                                <td><?= $invoice['issue_date'] ?? 'N/A' ?></td>
                                                <td class="<?= ($invoice['status'] === 'Overdue') ? 'text-red-600 font-semibold' : '' ?>">
                                                    <?= $invoice['due_date'] ?? 'N/A' ?>
                                                </td>
                                                <td class="font-semibold amount-masked" data-amount="<?= $invoice['amount'] ?? 0 ?>">
                                                    ₱<?= maskNumber($invoice['amount'] ?? 0) ?>
                                                </td>
                                                <td>
                                                    <?php
                                                    $status = $invoice['status'] ?? 'Pending';
                                                    $statusClass = match($status) {
                                                        'Overdue' => 'status-overdue',
                                                        'Pending' => 'status-pending',
                                                        default => 'status-pending'
                                                    };
                                                    ?>
                                                    <span class="status-badge <?= $statusClass ?>"><?= $status ?></span>
                                                </td>
                                                <td>
                                                    <button class="action-btn view" onclick="applyPaymentToInvoice(<?= $invoice['id'] ?>, <?= $invoice['amount'] ?>)">
                                                        Apply Payment
                                                    </button>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="action" value="send_reminder">
                                                        <input type="hidden" name="contact_id" value="<?= $invoice['contact_id'] ?>">
                                                        <button type="submit" class="action-btn edit">Remind</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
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
        document.addEventListener('DOMContentLoaded', function() {
            // Sidebar functionality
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

            // Number visibility toggle functionality
            const toggleBtn = document.getElementById('toggle-visibility');
            const visibilityIcon = document.getElementById('visibility-icon');
            let numbersVisible = false;

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function() {
                    numbersVisible = !numbersVisible;
                    toggleNumberVisibility(numbersVisible);
                    
                    if (numbersVisible) {
                        visibilityIcon.className = 'fa-solid fa-eye';
                    } else {
                        visibilityIcon.className = 'fa-solid fa-eye-slash';
                    }
                });
            }

            // Modal functionality
            const receivePaymentBtn = document.getElementById('receive-payment-btn');
            const receivePaymentModal = document.getElementById('receive-payment-modal');
            const notificationBtn = document.getElementById('notification-btn');
            const notificationModal = document.getElementById('notification-modal');
            const profileBtn = document.getElementById('profile-btn');
            const profileModal = document.getElementById('profile-modal');
            const closeButtons = document.querySelectorAll('.close-modal');
            const logoutBtn = document.getElementById('logout-btn');
            
            if (receivePaymentBtn) {
                receivePaymentBtn.addEventListener('click', function() {
                    receivePaymentModal.style.display = 'block';
                    // Reset form when opening modal
                    document.getElementById('receive-payment-form').reset();
                    document.getElementById('amount-input').value = '';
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

            // Form validation for payment form
            const paymentForm = document.getElementById('receive-payment-form');
            if (paymentForm) {
                paymentForm.addEventListener('submit', function(e) {
                    const amount = document.getElementById('amount-input').value;
                    if (amount <= 0) {
                        e.preventDefault();
                        alert('Amount must be greater than 0');
                        return false;
                    }
                    return true;
                });
            }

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
                                <div class="flex justify-between items-center mt-1">
                                    <div class="text-sm text-gray-500">${new Date(notification.created_at).toLocaleDateString()}</div>
                                    <button onclick="markNotificationRead(${notification.id})" class="text-xs text-blue-500 hover:text-blue-700">Mark as read</button>
                                </div>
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

            // Auto-fill amount when invoice is selected
            const invoiceSelect = document.getElementById('invoice-select');
            const amountInput = document.getElementById('amount-input');
            
            if (invoiceSelect && amountInput) {
                invoiceSelect.addEventListener('change', function() {
                    const selectedOption = this.options[this.selectedIndex];
                    if (selectedOption.value && selectedOption.dataset.amount) {
                        amountInput.value = selectedOption.dataset.amount;
                    } else {
                        amountInput.value = '';
                    }
                });
            }

            // Add event listeners for action buttons
            document.addEventListener('click', function(e) {
                // Handle delete payment
                if (e.target.classList.contains('delete-payment')) {
                    const paymentId = e.target.getAttribute('data-payment-id');
                    if (paymentId && confirm('Are you sure you want to delete this payment?')) {
                        window.location.href = `?action=delete_payment&id=${paymentId}`;
                    }
                }
                
                // Handle edit payment
                if (e.target.classList.contains('edit-payment')) {
                    const paymentId = e.target.getAttribute('data-payment-id');
                    alert('Edit functionality for payment ID: ' + paymentId + ' would open here');
                    // In a real application, you would open an edit modal with the payment data
                }
            });
        });
        
        // Toggle number visibility
        function toggleNumberVisibility(visible) {
            const amountElements = document.querySelectorAll('.amount-masked');
            
            amountElements.forEach(element => {
                const amount = element.getAttribute('data-amount');
                if (amount) {
                    if (visible) {
                        // Show actual number without decimal places
                        element.textContent = '₱' + parseInt(amount).toLocaleString('en-US');
                    } else {
                        // Show masked number
                        const numberStr = parseInt(amount).toString();
                        const maskedInteger = '*'.repeat(numberStr.length);
                        element.textContent = '₱' + maskedInteger;
                    }
                }
            });
        }
        
        function applyPaymentToInvoice(invoiceId, amount) {
            const modal = document.getElementById('receive-payment-modal');
            const form = document.getElementById('receive-payment-form');
            const invoiceSelect = form.querySelector('select[name="invoice_id"]');
            const amountInput = form.querySelector('input[name="amount"]');
            
            invoiceSelect.value = invoiceId;
            amountInput.value = amount;
            modal.style.display = 'block';
        }
        
        function markNotificationRead(notificationId) {
            window.location.href = `?action=mark_notification_read&notification_id=${notificationId}`;
        }
        
        function viewPaymentDetails(paymentId) {
            alert('View details for payment ID: ' + paymentId + '\n\nIn a real application, this would show detailed payment information.');
        }
    </script>
</body>
</html>