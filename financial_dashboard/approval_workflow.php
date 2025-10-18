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
$user_role = $_SESSION['user_role'] ?? 'user';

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

// Initialize data arrays
$pending_approvals = [];
$my_approvals = [];
$approval_history = [];
$workflow_steps = [];

// Handle approval actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['approve_proposal'])) {
            $proposal_id = $_POST['proposal_id'];
            $comments = $_POST['comments'] ?? '';
            
            // Check if user has permission to approve
            $check_stmt = $db->prepare("
                SELECT ws.id 
                FROM workflow_steps ws
                JOIN budget_proposals bp ON bp.department = ws.department 
                WHERE ws.approver_id = ? AND bp.id = ? AND ws.step_order = (
                    SELECT COALESCE(MAX(wa.step_completed), 0) + 1 
                    FROM workflow_approvals wa 
                    WHERE wa.proposal_id = ?
                )
            ");
            $check_stmt->execute([$user_id, $proposal_id, $proposal_id]);
            $can_approve = $check_stmt->fetch();
            
            if ($can_approve) {
                // Record approval
                $stmt = $db->prepare("
                    INSERT INTO workflow_approvals 
                    (proposal_id, approver_id, action, comments, step_completed) 
                    VALUES (?, ?, 'Approved', ?, (
                        SELECT COALESCE(MAX(step_completed), 0) + 1 
                        FROM workflow_approvals 
                        WHERE proposal_id = ?
                    ))
                ");
                $stmt->execute([$proposal_id, $user_id, $comments, $proposal_id]);
                
                // Check if this was the final approval
                $final_check = $db->prepare("
                    SELECT COUNT(*) as total_steps, 
                           (SELECT COALESCE(MAX(step_completed), 0) FROM workflow_approvals WHERE proposal_id = ?) as completed_steps
                    FROM workflow_steps 
                    WHERE department = (SELECT department FROM budget_proposals WHERE id = ?)
                ");
                $final_check->execute([$proposal_id, $proposal_id]);
                $step_info = $final_check->fetch();
                
                if ($step_info['completed_steps'] >= $step_info['total_steps']) {
                    // Final approval - update proposal status
                    $update_stmt = $db->prepare("
                        UPDATE budget_proposals 
                        SET status = 'Approved', approved_date = NOW()
                        WHERE id = ?
                    ");
                    $update_stmt->execute([$proposal_id]);
                    
                    // Create notification
                    $notify_stmt = $db->prepare("
                        INSERT INTO notifications (user_id, message, type) 
                        VALUES (
                            (SELECT submitted_by FROM budget_proposals WHERE id = ?),
                            'Your budget proposal has been fully approved!',
                            'success'
                        )
                    ");
                    $notify_stmt->execute([$proposal_id]);
                }
                
                $_SESSION['success_message'] = "Proposal approved successfully!";
            } else {
                $_SESSION['error_message'] = "You don't have permission to approve this proposal at this stage.";
            }
        }
        
        if (isset($_POST['reject_proposal'])) {
            $proposal_id = $_POST['proposal_id'];
            $comments = $_POST['comments'] ?? '';
            
            // Record rejection
            $stmt = $db->prepare("
                INSERT INTO workflow_approvals 
                (proposal_id, approver_id, action, comments, step_completed) 
                VALUES (?, ?, 'Rejected', ?, (
                    SELECT COALESCE(MAX(step_completed), 0) + 1 
                    FROM workflow_approvals 
                    WHERE proposal_id = ?
                ))
            ");
            $stmt->execute([$proposal_id, $user_id, $comments, $proposal_id]);
            
            // Update proposal status
            $update_stmt = $db->prepare("
                UPDATE budget_proposals 
                SET status = 'Rejected', rejected_date = NOW()
                WHERE id = ?
            ");
            $update_stmt->execute([$proposal_id]);
            
            // Create notification
            $notify_stmt = $db->prepare("
                INSERT INTO notifications (user_id, message, type) 
                VALUES (
                    (SELECT submitted_by FROM budget_proposals WHERE id = ?),
                    'Your budget proposal has been rejected.',
                    'warning'
                )
            ");
            $notify_stmt->execute([$proposal_id]);
            
            $_SESSION['success_message'] = "Proposal rejected successfully!";
        }
        
        if (isset($_POST['request_revision'])) {
            $proposal_id = $_POST['proposal_id'];
            $comments = $_POST['comments'] ?? '';
            
            // Record revision request
            $stmt = $db->prepare("
                INSERT INTO workflow_approvals 
                (proposal_id, approver_id, action, comments, step_completed) 
                VALUES (?, ?, 'Revision Requested', ?, (
                    SELECT COALESCE(MAX(step_completed), 0) 
                    FROM workflow_approvals 
                    WHERE proposal_id = ?
                ))
            ");
            $stmt->execute([$proposal_id, $user_id, $comments, $proposal_id]);
            
            // Update proposal status
            $update_stmt = $db->prepare("
                UPDATE budget_proposals 
                SET status = 'Revision Requested'
                WHERE id = ?
            ");
            $update_stmt->execute([$proposal_id]);
            
            // Create notification
            $notify_stmt = $db->prepare("
                INSERT INTO notifications (user_id, message, type) 
                VALUES (
                    (SELECT submitted_by FROM budget_proposals WHERE id = ?),
                    'Your budget proposal requires revisions.',
                    'info'
                )
            ");
            $notify_stmt->execute([$proposal_id]);
            
            $_SESSION['success_message'] = "Revision requested successfully!";
        }
        
    } catch (Exception $e) {
        error_log("Approval workflow error: " . $e->getMessage());
        $_SESSION['error_message'] = "Error processing request: " . $e->getMessage();
    }
}

// Load data based on user role and permissions
try {
    // Get proposals pending approval (for approvers)
    if (in_array($user_role, ['manager', 'director', 'finance', 'admin'])) {
        $pending_stmt = $db->prepare("
            SELECT DISTINCT bp.*, u.name as submitter_name,
                   d.name as department_name,
                   COUNT(bi.id) as item_count,
                   COALESCE(SUM(bi.total_cost), 0) as total_amount,
                   (
                       SELECT COALESCE(MAX(wa.step_completed), 0) 
                       FROM workflow_approvals wa 
                       WHERE wa.proposal_id = bp.id
                   ) as current_step,
                   (
                       SELECT ws.approver_role 
                       FROM workflow_steps ws 
                       WHERE ws.department = bp.department 
                       AND ws.step_order = (
                           SELECT COALESCE(MAX(wa.step_completed), 0) + 1 
                           FROM workflow_approvals wa 
                           WHERE wa.proposal_id = bp.id
                       )
                   ) as next_approver_role
            FROM budget_proposals bp
            JOIN users u ON bp.submitted_by = u.id
            JOIN departments d ON bp.department = d.id
            LEFT JOIN budget_items bi ON bp.id = bi.proposal_id
            WHERE bp.status = 'Submitted'
            AND EXISTS (
                SELECT 1 FROM workflow_steps ws 
                WHERE ws.department = bp.department 
                AND ws.step_order = (
                    SELECT COALESCE(MAX(wa.step_completed), 0) + 1 
                    FROM workflow_approvals wa 
                    WHERE wa.proposal_id = bp.id
                )
                AND (ws.approver_id = ? OR ws.approver_role = ?)
            )
            GROUP BY bp.id
            ORDER BY bp.submitted_date DESC
        ");
        $pending_stmt->execute([$user_id, $user_role]);
        $pending_approvals = $pending_stmt->fetchAll();
    }

    // Get approvals awaiting user's action
    $my_approvals_stmt = $db->prepare("
        SELECT bp.*, u.name as submitter_name, d.name as department_name,
               COUNT(bi.id) as item_count, COALESCE(SUM(bi.total_cost), 0) as total_amount,
               wa.action, wa.comments, wa.approved_at,
               ws.step_order, ws.approver_role
        FROM workflow_approvals wa
        JOIN budget_proposals bp ON wa.proposal_id = bp.id
        JOIN users u ON bp.submitted_by = u.id
        JOIN departments d ON bp.department = d.id
        JOIN workflow_steps ws ON wa.step_completed = ws.step_order AND bp.department = ws.department
        LEFT JOIN budget_items bi ON bp.id = bi.proposal_id
        WHERE wa.approver_id = ?
        GROUP BY wa.id, bp.id
        ORDER BY wa.approved_at DESC
        LIMIT 20
    ");
    $my_approvals_stmt->execute([$user_id]);
    $my_approvals = $my_approvals_stmt->fetchAll();

    // Get approval history for user's department
    $history_stmt = $db->prepare("
        SELECT bp.*, u.name as submitter_name, d.name as department_name,
               GROUP_CONCAT(DISTINCT CONCAT(ua.name, ' (', wa.action, ')') SEPARATOR ' → ') as approval_path,
               MAX(wa.approved_at) as last_action_date
        FROM budget_proposals bp
        JOIN users u ON bp.submitted_by = u.id
        JOIN departments d ON bp.department = d.id
        LEFT JOIN workflow_approvals wa ON bp.id = wa.proposal_id
        LEFT JOIN users ua ON wa.approver_id = ua.id
        WHERE bp.status IN ('Approved', 'Rejected')
        AND (bp.submitted_by = ? OR EXISTS (
            SELECT 1 FROM workflow_approvals wa2 
            WHERE wa2.proposal_id = bp.id AND wa2.approver_id = ?
        ))
        GROUP BY bp.id
        ORDER BY last_action_date DESC
        LIMIT 50
    ");
    $history_stmt->execute([$user_id, $user_id]);
    $approval_history = $history_stmt->fetchAll();

    // Get workflow steps configuration
    $workflow_stmt = $db->query("
        SELECT ws.*, d.name as department_name, u.name as approver_name
        FROM workflow_steps ws
        JOIN departments d ON ws.department = d.id
        LEFT JOIN users u ON ws.approver_id = u.id
        ORDER BY d.name, ws.step_order
    ");
    $workflow_steps = $workflow_stmt->fetchAll();

} catch (Exception $e) {
    error_log("Data load error: " . $e->getMessage());
}

// Handle logout
if (isset($_GET['logout']) && $_GET['logout'] === 'true') {
    $_SESSION = [];
    session_destroy();
    header("Location: login.php");
    exit;
}

// Safe output function
function safe_output($value, $default = '') {
    if ($value === null) {
        return $default;
    }
    return htmlspecialchars((string)$value);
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Approval Workflow | Financial Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        .status-pending {
            background-color: rgba(245, 158, 11, 0.1);
            color: #D97706;
        }
        .status-approved {
            background-color: rgba(34, 197, 94, 0.1);
            color: #16A34A;
        }
        .status-rejected {
            background-color: rgba(239, 68, 68, 0.1);
            color: #DC2626;
        }
        .status-revision {
            background-color: rgba(59, 130, 246, 0.1);
            color: #3B82F6;
        }
        .status-submitted {
            background-color: rgba(156, 163, 175, 0.1);
            color: #6B7280;
        }
        #sidebar {
            transition: transform 0.3s ease-in-out;
            background-color: #2f855A;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            z-index: 40;
        }
        
        #hamburger-btn {
            display: block !important;
        }
        
        @media (max-width: 768px) {
            #sidebar {
                transform: translateX(-100%);
                position: fixed;
                height: 100%;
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
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
        }
        
        .modal-content {
            background-color: #fefefe;
            margin: 5% auto;
            padding: 20px;
            border-radius: 8px;
            width: 90%;
            max-width: 600px;
            max-height: 90vh;
            overflow-y: auto;
            position: relative;
        }
        
        .close-modal {
            color: #aaa;
            float: right;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            position: absolute;
            right: 15px;
            top: 10px;
        }
        
        .close-modal:hover {
            color: black;
        }
        
        .form-group {
            margin-bottom: 1rem;
        }
        
        .form-label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
        }
        
        .form-input, .form-select, .form-textarea {
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
        }
        
        .form-input:focus, .form-select:focus, .form-textarea:focus {
            outline: none;
            border-color: #2f855A;
            box-shadow: 0 0 0 3px rgba(47, 133, 90, 0.2);
        }
        
        .btn {
            padding: 0.5rem 1rem;
            border-radius: 0.375rem;
            font-weight: 500;
            cursor: pointer;
            border: none;
            transition: background-color 0.2s;
        }
        
        .btn-primary {
            background-color: #2f855A;
            color: white;
        }
        
        .btn-primary:hover {
            background-color: #28644c;
        }
        
        .btn-secondary {
            background-color: #e5e7eb;
            color: #374151;
        }
        
        .btn-secondary:hover {
            background-color: #d1d5db;
        }
        
        .btn-success {
            background-color: #10B981;
            color: white;
        }
        
        .btn-success:hover {
            background-color: #059669;
        }
        
        .btn-warning {
            background-color: #F59E0B;
            color: white;
        }
        
        .btn-warning:hover {
            background-color: #D97706;
        }
        
        .btn-danger {
            background-color: #EF4444;
            color: white;
        }
        
        .btn-danger:hover {
            background-color: #DC2626;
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
            border: 1px solid;
            background: white;
        }
        
        .action-btn.view {
            background-color: #EFF6FF;
            color: #3B82F6;
            border-color: #3B82F6;
        }
        
        .action-btn.approve {
            background-color: #D1FAE5;
            color: #059669;
            border-color: #059669;
        }
        
        .action-btn.reject {
            background-color: #FEE2E2;
            color: #DC2626;
            border-color: #DC2626;
        }
        
        .action-btn.revision {
            background-color: #DBEAFE;
            color: #1D4ED8;
            border-color: #1D4ED8;
        }
        
        .metric-card {
            background: white;
            border-radius: 0.5rem;
            padding: 1.5rem;
            box-shadow: 0px 2px 6px rgba(0,0,0,0.08);
        }
        
        .workflow-step {
            display: flex;
            align-items: center;
            margin-bottom: 1rem;
            padding: 1rem;
            border-radius: 0.5rem;
            background: #f8fafc;
        }
        
        .step-number {
            width: 2rem;
            height: 2rem;
            border-radius: 50%;
            background: #2f855A;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            margin-right: 1rem;
        }
        
        .step-content {
            flex: 1;
        }
        
        .step-approver {
            font-weight: 600;
            color: #1f2937;
        }
        
        .step-role {
            color: #6b7280;
            font-size: 0.875rem;
        }
        
        .step-status {
            padding: 0.25rem 0.5rem;
            border-radius: 0.25rem;
            font-size: 0.75rem;
            font-weight: 500;
        }
        
        .status-completed {
            background-color: #D1FAE5;
            color: #065F46;
        }
        
        .status-current {
            background-color: #FEF3C7;
            color: #92400E;
        }
        
        .status-pending {
            background-color: #E5E7EB;
            color: #374151;
        }
        
        .approval-timeline {
            border-left: 2px solid #e5e7eb;
            margin-left: 1rem;
            padding-left: 2rem;
        }
        
        .timeline-item {
            position: relative;
            margin-bottom: 2rem;
        }
        
        .timeline-dot {
            position: absolute;
            left: -2.4rem;
            top: 0;
            width: 1rem;
            height: 1rem;
            border-radius: 50%;
            background: #2f855A;
        }
        
        .timeline-content {
            background: white;
            padding: 1rem;
            border-radius: 0.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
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
            transition: all 0.2s;
        }
        
        .tab:hover {
            color: #2f855A;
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

        /* Ensure buttons are clickable */
        button, .btn, .action-btn, .tab {
            cursor: pointer;
            user-select: none;
            -webkit-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
        }

        /* Prevent modal from blocking content when hidden */
        .modal[style*="display: none"] {
            z-index: -1;
        }

        .approval-item {
            transition: background-color 0.2s;
        }
        
        .approval-item:hover {
            background-color: #f9fafb;
        }
        
        .priority-high {
            border-left: 4px solid #EF4444;
        }
        
        .priority-medium {
            border-left: 4px solid #F59E0B;
        }
        
        .priority-low {
            border-left: 4px solid #10B981;
        }
    </style>
</head>
<body class="bg-gray-bg">
    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>
    
    <!-- Modal for user profile -->
    <div id="profile-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4">User Profile</h2>
            <div class="flex items-center mb-6">
                <i class="fa-solid fa-user text-[40px] bg-primary-green text-white px-3 py-3 rounded-full"></i>
                <div class="ml-4">
                    <h3 class="text-lg font-bold" id="profile-name"><?= safe_output($user['name']) ?></h3>
                    <p class="text-gray-500"><?= ucfirst(safe_output($user['role'])) ?></p>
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
                <div class="text-center text-gray-500 py-4">Loading notifications...</div>
            </div>
        </div>
    </div>

    <!-- Modal for approval actions -->
    <div id="approval-modal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h2 class="text-xl font-bold mb-4" id="approval-modal-title">Approve Proposal</h2>
            <form method="POST" id="approval-form">
                <input type="hidden" name="proposal_id" id="modal-proposal-id">
                <div class="form-group">
                    <label class="form-label">Comments</label>
                    <textarea name="comments" class="form-textarea" rows="4" placeholder="Enter your comments or feedback..."></textarea>
                </div>
                <div class="flex space-x-2 mt-6">
                    <button type="button" class="btn btn-secondary flex-1" onclick="closeModal('approval-modal')">Cancel</button>
                    <button type="submit" name="approve_proposal" class="btn btn-success flex-1" id="approve-btn">
                        <i class="fa-solid fa-check mr-2"></i>Approve
                    </button>
                    <button type="submit" name="reject_proposal" class="btn btn-danger flex-1" id="reject-btn">
                        <i class="fa-solid fa-times mr-2"></i>Reject
                    </button>
                    <button type="submit" name="request_revision" class="btn btn-warning flex-1" id="revision-btn">
                        <i class="fa-solid fa-edit mr-2"></i>Request Revision
                    </button>
                </div>
            </form>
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
                            <div class="submenu mt-1" id="collection-submenu">
                                <a href="payment_entry_collection.php" class="submenu-item transition-colors duration-200">Payment Entry</a>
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
                            <div class="submenu mt-1 active" id="budget-submenu">
                                <a href="budget_proposal.php" class="submenu-item transition-colors duration-200">Budget Proposal</a>
                                <a href="approval_workflow.php" class="submenu-item active transition-colors duration-200">Approval Workflow</a>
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
                        <h1 class="text-2xl font-bold text-white">Approval Workflow</h1>
                        <p class="text-sm text-white/90">Manage and track budget proposal approvals</p>
                    </div>
                </div>
                <div class="flex items-center space-x-1">
                    <button id="notification-btn" class="relative p-2 transition duration-200 focus:outline-none">
                        <i class="fa-solid fa-bell text-xl text-white"></i>
                        <span class="absolute -top-1 -right-1 bg-red-500 text-white rounded-full w-5 h-5 text-xs flex items-center justify-center hidden" id="notification-badge">3</span>
                    </button>
                    <div id="profile-btn" class="flex items-center space-x-2 cursor-pointer px-3 py-2 transition duration-200 hover:bg-green-600 rounded">
                        <i class="fa-solid fa-user text-[18px] bg-white text-primary-green px-2.5 py-2 rounded-full"></i>
                        <span class="text-white font-medium"><?= safe_output($user['name']) ?></span>
                        <i class="fa-solid fa-chevron-down text-sm text-white"></i>
                    </div>
                </div>
            </div>
            
            <div class="p-6 flex-1">
                <!-- Success/Error Messages -->
                <?php if (isset($_SESSION['success_message'])): ?>
                    <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                        <?= safe_output($_SESSION['success_message']) ?>
                        <?php unset($_SESSION['success_message']); ?>
                    </div>
                <?php endif; ?>
                
                <?php if (isset($_SESSION['error_message'])): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?= safe_output($_SESSION['error_message']) ?>
                        <?php unset($_SESSION['error_message']); ?>
                    </div>
                <?php endif; ?>

                <!-- Quick Stats -->
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                    <div class="stat-card">
                        <div class="stat-value text-primary-green"><?= count($pending_approvals) ?></div>
                        <div class="stat-label">Pending My Approval</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value text-blue-600"><?= count($my_approvals) ?></div>
                        <div class="stat-label">My Decisions</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value text-orange-600">
                            <?= count(array_filter($my_approvals, fn($a) => $a['action'] === 'Approved')) ?>
                        </div>
                        <div class="stat-label">Approved by Me</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value text-green-600">
                            <?= count(array_filter($approval_history, fn($h) => $h['status'] === 'Approved')) ?>
                        </div>
                        <div class="stat-label">Total Approved</div>
                    </div>
                </div>

                <!-- Tabs for different views -->
                <div class="tab-container">
                    <div class="tab active" data-tab="pending">Pending Approval</div>
                    <div class="tab" data-tab="my-approvals">My Decisions</div>
                    <div class="tab" data-tab="history">Approval History</div>
                    <div class="tab" data-tab="workflow">Workflow Setup</div>
                </div>

                <!-- Pending Approval Tab -->
                <div class="tab-content active" id="pending-tab">
                    <div class="metric-card">
                        <h3 class="text-lg font-semibold mb-4">Proposals Pending My Approval</h3>
                        <?php if (empty($pending_approvals)): ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fa-solid fa-inbox text-4xl mb-4 text-gray-300"></i>
                                <p class="text-lg">No proposals pending your approval</p>
                                <p class="text-sm">All caught up! New proposals will appear here when they reach your approval stage.</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Proposal Title</th>
                                            <th>Department</th>
                                            <th>Submitter</th>
                                            <th>Amount</th>
                                            <th>Current Stage</th>
                                            <th>Days Pending</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pending_approvals as $proposal): 
                                            $days_pending = floor((time() - strtotime($proposal['submitted_date'])) / (60 * 60 * 24));
                                            $priority = $days_pending > 7 ? 'high' : ($days_pending > 3 ? 'medium' : 'low');
                                        ?>
                                            <tr class="approval-item priority-<?= $priority ?>">
                                                <td class="font-medium"><?= safe_output($proposal['title']) ?></td>
                                                <td><?= safe_output($proposal['department_name']) ?></td>
                                                <td><?= safe_output($proposal['submitter_name']) ?></td>
                                                <td class="font-semibold">₱<?= number_format($proposal['total_amount'], 2) ?></td>
                                                <td>
                                                    <span class="status-badge status-pending">
                                                        <?= safe_output($proposal['next_approver_role']) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="<?= $days_pending > 7 ? 'text-red-600 font-semibold' : ($days_pending > 3 ? 'text-orange-600' : 'text-gray-600') ?>">
                                                        <?= $days_pending ?> days
                                                    </span>
                                                </td>
                                                <td>
                                                    <button class="action-btn view" onclick="viewProposal(<?= $proposal['id'] ?>)">
                                                        <i class="fa-solid fa-eye mr-1"></i>View
                                                    </button>
                                                    <button class="action-btn approve" onclick="openApprovalModal(<?= $proposal['id'] ?>, 'approve')">
                                                        <i class="fa-solid fa-check mr-1"></i>Approve
                                                    </button>
                                                    <button class="action-btn revision" onclick="openApprovalModal(<?= $proposal['id'] ?>, 'revision')">
                                                        <i class="fa-solid fa-edit mr-1"></i>Revise
                                                    </button>
                                                    <button class="action-btn reject" onclick="openApprovalModal(<?= $proposal['id'] ?>, 'reject')">
                                                        <i class="fa-solid fa-times mr-1"></i>Reject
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

                <!-- My Approvals Tab -->
                <div class="tab-content" id="my-approvals-tab">
                    <div class="metric-card">
                        <h3 class="text-lg font-semibold mb-4">My Approval Decisions</h3>
                        <?php if (empty($my_approvals)): ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fa-solid fa-clipboard-check text-4xl mb-4 text-gray-300"></i>
                                <p class="text-lg">No approval decisions made yet</p>
                                <p class="text-sm">Your approval decisions will appear here once you start reviewing proposals.</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Proposal Title</th>
                                            <th>Department</th>
                                            <th>Submitter</th>
                                            <th>Amount</th>
                                            <th>My Action</th>
                                            <th>Date</th>
                                            <th>Comments</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($my_approvals as $approval): ?>
                                            <tr class="approval-item">
                                                <td class="font-medium"><?= safe_output($approval['title']) ?></td>
                                                <td><?= safe_output($approval['department_name']) ?></td>
                                                <td><?= safe_output($approval['submitter_name']) ?></td>
                                                <td class="font-semibold">₱<?= number_format($approval['total_amount'], 2) ?></td>
                                                <td>
                                                    <span class="status-badge status-<?= strtolower($approval['action']) ?>">
                                                        <?= safe_output($approval['action']) ?>
                                                    </span>
                                                </td>
                                                <td><?= date('M j, Y g:i A', strtotime($approval['approved_at'])) ?></td>
                                                <td class="max-w-xs truncate"><?= safe_output($approval['comments']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Approval History Tab -->
                <div class="tab-content" id="history-tab">
                    <div class="metric-card">
                        <h3 class="text-lg font-semibold mb-4">Approval History</h3>
                        <?php if (empty($approval_history)): ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fa-solid fa-history text-4xl mb-4 text-gray-300"></i>
                                <p class="text-lg">No approval history found</p>
                                <p class="text-sm">Approval history will appear here once proposals go through the workflow.</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Proposal Title</th>
                                            <th>Department</th>
                                            <th>Submitter</th>
                                            <th>Amount</th>
                                            <th>Final Status</th>
                                            <th>Approval Path</th>
                                            <th>Completed Date</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($approval_history as $history): ?>
                                            <tr class="approval-item">
                                                <td class="font-medium"><?= safe_output($history['title']) ?></td>
                                                <td><?= safe_output($history['department_name']) ?></td>
                                                <td><?= safe_output($history['submitter_name']) ?></td>
                                                <td class="font-semibold">₱<?= number_format($history['total_amount'], 2) ?></td>
                                                <td>
                                                    <span class="status-badge status-<?= strtolower($history['status']) ?>">
                                                        <?= safe_output($history['status']) ?>
                                                    </span>
                                                </td>
                                                <td class="max-w-xs truncate"><?= safe_output($history['approval_path']) ?></td>
                                                <td><?= date('M j, Y', strtotime($history['last_action_date'])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Workflow Setup Tab -->
                <div class="tab-content" id="workflow-tab">
                    <div class="metric-card">
                        <div class="flex justify-between items-center mb-4">
                            <h3 class="text-lg font-semibold">Approval Workflow Configuration</h3>
                            <?php if (in_array($user_role, ['admin', 'finance'])): ?>
                                <button class="btn btn-primary" onclick="openWorkflowModal()">
                                    <i class="fa-solid fa-plus mr-2"></i>Add Workflow Step
                                </button>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (empty($workflow_steps)): ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fa-solid fa-sitemap text-4xl mb-4 text-gray-300"></i>
                                <p class="text-lg">No workflow steps configured</p>
                                <p class="text-sm">Workflow steps define the approval process for budget proposals.</p>
                            </div>
                        <?php else: ?>
                            <?php
                            $grouped_steps = [];
                            foreach ($workflow_steps as $step) {
                                $grouped_steps[$step['department_name']][] = $step;
                            }
                            ?>
                            
                            <?php foreach ($grouped_steps as $department => $steps): ?>
                                <div class="mb-6">
                                    <h4 class="font-semibold text-lg mb-3"><?= safe_output($department) ?></h4>
                                    <div class="space-y-3">
                                        <?php foreach ($steps as $step): ?>
                                            <div class="workflow-step">
                                                <div class="step-number"><?= $step['step_order'] ?></div>
                                                <div class="step-content">
                                                    <div class="step-approver">
                                                        <?= safe_output($step['approver_name'] ?: $step['approver_role']) ?>
                                                    </div>
                                                    <div class="step-role">
                                                        <?= safe_output($step['approver_role']) ?>
                                                    </div>
                                                </div>
                                                <div class="step-status status-completed">
                                                    Active
                                                </div>
                                                <?php if (in_array($user_role, ['admin', 'finance'])): ?>
                                                    <button class="action-btn edit ml-2" onclick="editWorkflowStep(<?= $step['id'] ?>)">
                                                        <i class="fa-solid fa-edit mr-1"></i>Edit
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Workflow Explanation -->
                <div class="metric-card mt-6">
                    <h3 class="text-lg font-semibold mb-4">How the Approval Workflow Works</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="p-4 border border-gray-200 rounded-lg">
                            <div class="flex items-center mb-2">
                                <div class="w-8 h-8 bg-primary-green rounded-full flex items-center justify-center mr-3">
                                    <span class="text-white font-bold">1</span>
                                </div>
                                <h4 class="font-semibold">Submission</h4>
                            </div>
                            <p class="text-sm text-gray-600">Users submit budget proposals which enter the approval workflow automatically.</p>
                        </div>
                        <div class="p-4 border border-gray-200 rounded-lg">
                            <div class="flex items-center mb-2">
                                <div class="w-8 h-8 bg-primary-green rounded-full flex items-center justify-center mr-3">
                                    <span class="text-white font-bold">2</span>
                                </div>
                                <h4 class="font-semibold">Sequential Approval</h4>
                            </div>
                            <p class="text-sm text-gray-600">Proposals move through configured approval steps in sequence, with each approver making a decision.</p>
                        </div>
                        <div class="p-4 border border-gray-200 rounded-lg">
                            <div class="flex items-center mb-2">
                                <div class="w-8 h-8 bg-primary-green rounded-full flex items-center justify-center mr-3">
                                    <span class="text-white font-bold">3</span>
                                </div>
                                <h4 class="font-semibold">Final Decision</h4>
                            </div>
                            <p class="text-sm text-gray-600">Once all steps are completed, the proposal is either approved or rejected based on the final decision.</p>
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
            console.log('DOM loaded - initializing event listeners');
            
            // Sidebar functionality
            const hamburgerBtn = document.getElementById('hamburger-btn');
            const closeSidebar = document.getElementById('close-sidebar');
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('overlay');
            const mainContent = document.getElementById('main-content');

            function toggleSidebar() {
                console.log('Toggle sidebar clicked');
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
                    console.log('Close sidebar clicked');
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
                    console.log('Overlay clicked');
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
                    
                    if (submenu) {
                        submenu.classList.toggle('active');
                    }
                    if (arrow) {
                        arrow.classList.toggle('rotate-180');
                    }
                });
            });

            // Modal functionality
            const notificationBtn = document.getElementById('notification-btn');
            const notificationModal = document.getElementById('notification-modal');
            const profileBtn = document.getElementById('profile-btn');
            const profileModal = document.getElementById('profile-modal');
            const closeButtons = document.querySelectorAll('.close-modal');
            const logoutBtn = document.getElementById('logout-btn');
            
            if (notificationBtn && notificationModal) {
                notificationBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    notificationModal.style.display = 'block';
                    loadNotifications();
                });
            }
            
            if (profileBtn && profileModal) {
                profileBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    profileModal.style.display = 'block';
                });
            }
            
            closeButtons.forEach(button => {
                button.addEventListener('click', function() {
                    closeAllModals();
                });
            });
            
            window.addEventListener('click', function(event) {
                if (event.target.classList.contains('modal')) {
                    closeAllModals();
                }
            });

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

            // Load notifications
            function loadNotifications() {
                const notifications = <?php echo json_encode($notifications ?? []); ?>;
                const notificationList = document.getElementById('notification-list');
                const notificationBadge = document.getElementById('notification-badge');
                
                if (notificationBadge) {
                    const unreadCount = <?php echo count($unread_notifications ?? []); ?>;
                    if (unreadCount > 0) {
                        notificationBadge.textContent = unreadCount > 9 ? '9+' : unreadCount;
                        notificationBadge.classList.remove('hidden');
                    } else {
                        notificationBadge.classList.add('hidden');
                    }
                }
                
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
            
            loadNotifications();

            // Logout functionality
            if (logoutBtn) {
                logoutBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (confirm('Are you sure you want to logout?')) {
                        window.location.href = '?logout=true';
                    }
                });
            }
        });

        // Modal functions
        function openModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.style.display = 'block';
            }
        }

        function closeModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.style.display = 'none';
            }
        }

        function closeAllModals() {
            const modals = document.querySelectorAll('.modal');
            modals.forEach(modal => {
                modal.style.display = 'none';
            });
        }

        // Approval workflow functions
        function openApprovalModal(proposalId, action) {
            const modal = document.getElementById('approval-modal');
            const form = document.getElementById('approval-form');
            const title = document.getElementById('approval-modal-title');
            const proposalIdInput = document.getElementById('modal-proposal-id');
            
            // Hide all action buttons first
            document.getElementById('approve-btn').style.display = 'none';
            document.getElementById('reject-btn').style.display = 'none';
            document.getElementById('revision-btn').style.display = 'none';
            
            // Show only the relevant button and set title
            proposalIdInput.value = proposalId;
            
            switch(action) {
                case 'approve':
                    title.textContent = 'Approve Proposal';
                    document.getElementById('approve-btn').style.display = 'block';
                    break;
                case 'reject':
                    title.textContent = 'Reject Proposal';
                    document.getElementById('reject-btn').style.display = 'block';
                    break;
                case 'revision':
                    title.textContent = 'Request Revision';
                    document.getElementById('revision-btn').style.display = 'block';
                    break;
            }
            
            modal.style.display = 'block';
        }

        function viewProposal(proposalId) {
            window.open(`budget_proposal_view.php?id=${proposalId}`, '_blank');
        }

        function openWorkflowModal() {
            alert('Workflow configuration modal would open here');
            // In a real implementation, this would open a modal for adding workflow steps
        }

        function editWorkflowStep(stepId) {
            alert(`Edit workflow step ${stepId} - functionality would be implemented here`);
            // In a real implementation, this would open a modal for editing workflow steps
        }

        // Auto-refresh pending approvals every 30 seconds
        setInterval(() => {
            // In a real implementation, this would refresh the pending approvals list
            console.log('Auto-refreshing pending approvals...');
        }, 30000);
    </script>
</body>
</html>