<?php
/**
 * WhatsApp-Like Chat Application - Single File
 * Tech Stack: PHP, MySQL, HTML, CSS (Tailwind), Vanilla JS
 */

// -------------------------------------------------------------------------
// 1. CONFIGURATION & DATABASE CONNECTION
// -------------------------------------------------------------------------
session_start();
date_default_timezone_set('UTC');

// EDIT THESE CREDENTIALS FOR YOUR INFINITYFREE/LOCAL SETUP
$DB_HOST = 'sql101.infinityfree.com';
$DB_NAME = 'if0_41407806_darkchats';
$DB_USER = 'if0_41407806';
$DB_PASS = '3P1tcNrh00AOP';

$pdo = null;

try {
    // Attempt connection
    $dsn = "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4";
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Auto-create Tables
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(50) NOT NULL,
        email VARCHAR(100) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        status ENUM('online', 'offline') DEFAULT 'offline',
        last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_id INT NOT NULL,
        receiver_id INT NOT NULL,
        message TEXT NOT NULL,
        is_read TINYINT(1) DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (sender_id) REFERENCES users(id),
        FOREIGN KEY (receiver_id) REFERENCES users(id),
        INDEX (sender_id),
        INDEX (receiver_id),
        INDEX (is_read)
    )");

    // Seed Test Users
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
    $stmt->execute(['user1@test.com']);
    if ($stmt->fetchColumn() == 0) {
        $pass = password_hash('123456', PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)")
            ->execute(['User One', 'user1@test.com', $pass]);
        $pdo->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)")
            ->execute(['User Two', 'user2@test.com', $pass]);
    }

} catch (PDOException $e) {
    die("<div style='text-align:center; padding:20px; font-family:sans-serif;'>
        <h1>Database Connection Failed</h1>
        <p>Please edit the database credentials at the top of <code>index.php</code>.</p>
        <p>Error: " . htmlspecialchars($e->getMessage()) . "</p>
    </div>");
}

// -------------------------------------------------------------------------
// 2. BACKEND API HANDLERS (POST REQUESTS)
// -------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['api'])) {
    header('Content-Type: application/json');

    function jsonResponse($status, $data = [], $message = '') {
        echo json_encode(['status' => $status, 'data' => $data, 'message' => $message]);
        exit;
    }

    $api = $_POST['api'];
    $userId = $_SESSION['user_id'] ?? null;

    // --- PUBLIC ROUTES ---

    if ($api === 'login') {
        $email = filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL);
        $password = $_POST['password'] ?? '';

        if (!$email || !$password) jsonResponse('error', [], 'All fields required');

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['name'];
            
            // Set online
            $pdo->prepare("UPDATE users SET status = 'online', last_seen = NOW() WHERE id = ?")->execute([$user['id']]);
            
            jsonResponse('success');
        } else {
            jsonResponse('error', [], 'Invalid credentials');
        }
    }

    if ($api === 'register') {
        $name = htmlspecialchars($_POST['name'] ?? '');
        $email = filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL);
        $password = $_POST['password'] ?? '';

        if (!$name || !$email || !$password) jsonResponse('error', [], 'All fields required');

        // Check if email exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) jsonResponse('error', [], 'Email already registered');

        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            $stmt = $pdo->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)");
            $stmt->execute([$name, $email, $hash]);
            jsonResponse('success', [], 'Registration successful. Please login.');
        } catch (Exception $e) {
            jsonResponse('error', [], 'Database error');
        }
    }

    // --- PROTECTED ROUTES ---
    
    if (!$userId) {
        jsonResponse('auth_error', [], 'Unauthorized');
    }

    if ($api === 'logout') {
        $pdo->prepare("UPDATE users SET status = 'offline' WHERE id = ?")->execute([$userId]);
        session_destroy();
        jsonResponse('success');
    }

    if ($api === 'update_status') {
        // Heartbeat to keep user 'online'
        $pdo->prepare("UPDATE users SET status = 'online', last_seen = NOW() WHERE id = ?")->execute([$userId]);
        jsonResponse('success');
    }

    if ($api === 'get_users') {
        // Fetch users with their last message info and unread count
        // Using a subquery for efficient fetching on shared hosting
        $sql = "
            SELECT 
                u.id, u.name, u.status, u.last_seen,
                (SELECT message FROM messages m 
                 WHERE (m.sender_id = u.id AND m.receiver_id = :me) 
                    OR (m.sender_id = :me AND m.receiver_id = u.id) 
                 ORDER BY m.created_at DESC LIMIT 1) as last_msg,
                (SELECT created_at FROM messages m 
                 WHERE (m.sender_id = u.id AND m.receiver_id = :me) 
                    OR (m.sender_id = :me AND m.receiver_id = u.id) 
                 ORDER BY m.created_at DESC LIMIT 1) as last_msg_time,
                (SELECT COUNT(*) FROM messages m 
                 WHERE m.sender_id = u.id AND m.receiver_id = :me AND m.is_read = 0) as unread_count
            FROM users u
            WHERE u.id != :me
            ORDER BY last_msg_time DESC, u.name ASC
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['me' => $userId]);
        $users = $stmt->fetchAll();
        
        jsonResponse('success', $users);
    }

    if ($api === 'get_messages') {
        $chatUserId = $_POST['chat_user_id'] ?? 0;
        $lastId = $_POST['last_message_id'] ?? 0;

        if (!$chatUserId) jsonResponse('error', [], 'No chat user specified');

        $sql = "
            SELECT m.*, 
                   DATE_FORMAT(m.created_at, '%H:%i') as time_formatted 
            FROM messages m 
            WHERE ((m.sender_id = :me AND m.receiver_id = :other) 
               OR (m.sender_id = :other AND m.receiver_id = :me))
            AND m.id > :last_id
            ORDER BY m.created_at ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'me' => $userId,
            'other' => $chatUserId,
            'last_id' => $lastId
        ]);
        $messages = $stmt->fetchAll();

        // Also get user status info for header
        $stmtUser = $pdo->prepare("SELECT name, status, last_seen FROM users WHERE id = ?");
        $stmtUser->execute([$chatUserId]);
        $userData = $stmtUser->fetch();

        jsonResponse('success', ['messages' => $messages, 'user' => $userData]);
    }

    if ($api === 'send_message') {
        $receiverId = $_POST['receiver_id'] ?? 0;
        $message = trim($_POST['message'] ?? '');

        if (!$receiverId || empty($message)) jsonResponse('error', [], 'Message empty');

        $stmt = $pdo->prepare("INSERT INTO messages (sender_id, receiver_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$userId, $receiverId, htmlspecialchars($message)]);
        
        jsonResponse('success');
    }

    if ($api === 'mark_read') {
        $senderId = $_POST['sender_id'] ?? 0;
        if ($senderId) {
            $stmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0");
            $stmt->execute([$senderId, $userId]);
        }
        jsonResponse('success');
    }

    exit;
}

// -------------------------------------------------------------------------
// 3. FRONTEND (HTML/CSS/JS)
// -------------------------------------------------------------------------
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>DarkChats</title>
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        /* Custom Scrollbar */
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }
        ::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

        /* Background Pattern */
        .chat-bg {
            background-color: #e5ddd5;
            background-image: url("data:image/svg+xml,%3Csvg width='100' height='100' viewBox='0 0 100 100' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M11 18c3.866 0 7-3.134 7-7s-3.134-7-7-7-7 3.134-7 7 3.134 7 7 7zm48 25c3.866 0 7-3.134 7-7s-3.134-7-7-7-7 3.134-7 7 3.134 7 7 7zm-43-7c1.657 0 3-1.343 3-3s-1.343-3-3-3-3 1.343-3 3 1.343 3 3 3zm63 31c1.657 0 3-1.343 3-3s-1.343-3-3-3-3 1.343-3 3 1.343 3 3 3zM34 90c1.657 0 3-1.343 3-3s-1.343-3-3-3-3 1.343-3 3 1.343 3 3 3zm56-76c1.657 0 3-1.343 3-3s-1.343-3-3-3-3 1.343-3 3 1.343 3 3 3zM12 86c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm28-65c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm23-11c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm-6 60c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm29 22c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zM32 63c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm57-13c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm-9-21c1.105 0 2-.895 2-2s-.895-2-2-2-2 .895-2 2 .895 2 2 2zM60 91c1.105 0 2-.895 2-2s-.895-2-2-2-2 .895-2 2 .895 2 2 2zM35 41c1.105 0 2-.895 2-2s-.895-2-2-2-2 .895-2 2 .895 2 2 2zM12 60c1.105 0 2-.895 2-2s-.895-2-2-2-2 .895-2 2 .895 2 2 2z' fill='%239C92AC' fill-opacity='0.1' fill-rule='evenodd'/%3E%3C/svg%3E");
        }
    </style>
</head>
<body class="bg-gray-100 h-screen w-full overflow-hidden text-gray-800 font-sans">

<?php if (!isset($_SESSION['user_id'])): ?>
    <!-- ----------------------- AUTH VIEW ----------------------- -->
    <div class="h-full w-full flex items-center justify-center p-4 bg-teal-600">
        <div class="bg-white rounded-lg shadow-xl w-full max-w-md overflow-hidden">
            <!-- Header -->
            <div class="bg-teal-700 p-6 text-center">
                <h1 class="text-2xl font-bold text-white mb-2">DarkChats</h1>
                <p class="text-teal-100 text-sm">Real-time Chat</p>
            </div>
            
            <!-- Forms -->
            <div class="p-8">
                <!-- Login Form -->
                <form id="loginForm" class="space-y-4">
                    <h2 class="text-xl font-semibold mb-4 text-gray-700">Sign In</h2>
                    <div>
                        <label class="block text-sm font-medium text-gray-600">Email</label>
                        <input type="email" name="email" required class="w-full mt-1 p-3 border rounded-lg focus:ring-2 focus:ring-teal-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-600">Password</label>
                        <input type="password" name="password" required class="w-full mt-1 p-3 border rounded-lg focus:ring-2 focus:ring-teal-500 outline-none">
                    </div>
                    <button type="submit" class="w-full bg-teal-600 text-white p-3 rounded-lg hover:bg-teal-700 transition font-semibold">Login</button>
                    <p class="text-center text-sm text-gray-500 mt-4">
                        Don't have an account? <a href="#" onclick="toggleAuth('register')" class="text-teal-600 hover:underline">Register</a>
                    </p>
                </form>

                <!-- Register Form (Hidden) -->
                <form id="registerForm" class="space-y-4 hidden">
                    <h2 class="text-xl font-semibold mb-4 text-gray-700">Create Account</h2>
                    <div>
                        <label class="block text-sm font-medium text-gray-600">Full Name</label>
                        <input type="text" name="name" required class="w-full mt-1 p-3 border rounded-lg focus:ring-2 focus:ring-teal-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-600">Email</label>
                        <input type="email" name="email" required class="w-full mt-1 p-3 border rounded-lg focus:ring-2 focus:ring-teal-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-600">Password</label>
                        <input type="password" name="password" required class="w-full mt-1 p-3 border rounded-lg focus:ring-2 focus:ring-teal-500 outline-none">
                    </div>
                    <button type="submit" class="w-full bg-green-600 text-white p-3 rounded-lg hover:bg-green-700 transition font-semibold">Register</button>
                    <p class="text-center text-sm text-gray-500 mt-4">
                        Already have an account? <a href="#" onclick="toggleAuth('login')" class="text-teal-600 hover:underline">Login</a>
                    </p>
                </form>
            </div>
            
            <!-- Default Users Info -->
            <div class="bg-gray-50 p-4 border-t text-xs text-gray-500">
                <p class="font-bold">For Your Secret Chats</p>
              
            </div>
        </div>
    </div>

    <script>
        function toggleAuth(type) {
            document.getElementById('loginForm').classList.toggle('hidden', type === 'register');
            document.getElementById('registerForm').classList.toggle('hidden', type === 'login');
        }

        async function handleAuth(e, type) {
            e.preventDefault();
            const formData = new FormData(e.target);
            formData.append('api', type);

            try {
                const res = await fetch('', { method: 'POST', body: formData });
                const json = await res.json();
                if (json.status === 'success') {
                    if (type === 'register') {
                        alert(json.message);
                        toggleAuth('login');
                    } else {
                        window.location.reload();
                    }
                } else {
                    alert(json.message);
                }
            } catch (err) {
                console.error(err);
                alert('Connection error');
            }
        }

        document.getElementById('loginForm').addEventListener('submit', (e) => handleAuth(e, 'login'));
        document.getElementById('registerForm').addEventListener('submit', (e) => handleAuth(e, 'register'));
    </script>

<?php else: ?>
    <!-- ----------------------- CHAT VIEW ----------------------- -->
    
    <!-- Large Screen Container -->
    <div class="container mx-auto h-full max-w-7xl shadow-xl overflow-hidden bg-white flex">
        
        <!-- SIDEBAR (Users List) -->
        <div id="sidebar" class="w-full md:w-1/3 lg:w-1/4 h-full bg-white border-r flex flex-col z-20 absolute md:relative transition-transform duration-300">
            <!-- Header -->
            <div class="h-16 bg-gray-100 border-b flex items-center justify-between px-4 shrink-0">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 rounded-full bg-gray-300 flex items-center justify-center text-gray-600">
                        <i class="fas fa-user"></i>
                    </div>
                    <span class="font-semibold text-gray-700"><?php echo htmlspecialchars($_SESSION['user_name']); ?></span>
                </div>
                <div class="flex space-x-3 text-gray-500">
                    <button onclick="logout()" title="Logout" class="hover:text-red-500"><i class="fas fa-sign-out-alt"></i></button>
                </div>
            </div>
            
            <!-- Search (Visual Only) -->
            <div class="p-2 bg-white border-b shrink-0">
                <div class="bg-gray-100 rounded-lg p-2 flex items-center">
                    <i class="fas fa-search text-gray-400 ml-2"></i>
                    <input type="text" placeholder="Search or start new chat" class="bg-transparent border-none ml-2 text-sm w-full focus:outline-none">
                </div>
            </div>

            <!-- User List -->
            <div id="userList" class="flex-1 overflow-y-auto">
                <!-- Users injected via JS -->
                <div class="p-4 text-center text-gray-500 text-sm">Loading contacts...</div>
            </div>
        </div>

        <!-- MAIN CHAT AREA -->
        <div id="chatArea" class="w-full md:w-2/3 lg:w-3/4 h-full flex flex-col bg-gray-200 hidden md:flex absolute md:relative inset-0 z-10">
            
            <!-- Empty State -->
            <div id="emptyState" class="hidden md:flex flex-col items-center justify-center h-full text-center p-10 chat-bg">
                <div class="bg-white p-6 rounded-full mb-4 shadow-sm">
                    <i class="fas fa-comments text-4xl text-gray-400"></i>
                </div>
                <h2 class="text-2xl text-gray-600 font-light mb-2">Welcome to DarkChats</h2>
                <p class="text-gray-500 text-sm">Select a chat to start messaging.</p>
                <div class="mt-8 text-xs text-gray-400 border-t pt-4 w-64">
                    <i class="fas fa-lock text-[10px]"></i> End-to-end encrypted (Simulated)
                </div>
            </div>

            <!-- Active Chat Interface -->
            <div id="activeChat" class="flex flex-col h-full hidden w-full">
                <!-- Header -->
                <div class="h-16 bg-gray-100 border-b flex items-center justify-between px-4 shrink-0 shadow-sm z-20">
                    <div class="flex items-center">
                        <button class="md:hidden mr-3 text-gray-600" onclick="closeChat()">
                            <i class="fas fa-arrow-left"></i>
                        </button>
                        <div class="w-10 h-10 rounded-full bg-teal-100 flex items-center justify-center text-teal-700 mr-3">
                            <i class="fas fa-user"></i>
                        </div>
                        <div class="flex flex-col">
                            <span id="chatUserName" class="font-semibold text-gray-800 text-sm leading-tight">User</span>
                            <span id="chatUserStatus" class="text-xs text-gray-500 leading-tight">Offline</span>
                        </div>
                    </div>
                    <div class="text-gray-500 space-x-4">
                        <i class="fas fa-video hover:text-teal-600 cursor-pointer"></i>
                        <i class="fas fa-phone hover:text-teal-600 cursor-pointer"></i>
                        <i class="fas fa-ellipsis-v hover:text-teal-600 cursor-pointer"></i>
                    </div>
                </div>

                <!-- Messages -->
                <div id="messagesContainer" class="flex-1 overflow-y-auto p-4 chat-bg space-y-2">
                    <!-- Messages injected via JS -->
                </div>

                <!-- Input -->
                <div class="bg-gray-100 p-2 md:p-3 flex items-end space-x-2 shrink-0 z-20">
                    <button class="p-3 text-gray-500 hover:text-gray-700"><i class="far fa-smile text-xl"></i></button>
                    <button class="p-3 text-gray-500 hover:text-gray-700"><i class="fas fa-plus text-xl"></i></button>
                    <div class="flex-1 bg-white rounded-lg flex items-center border focus-within:ring-1 ring-teal-500">
                        <input type="text" id="messageInput" class="w-full p-3 bg-transparent outline-none max-h-32 overflow-y-auto" placeholder="Type a message">
                    </div>
                    <button onclick="sendMessage()" class="p-3 text-teal-600 hover:text-teal-700"><i class="fas fa-paper-plane text-xl"></i></button>
                </div>
            </div>
        </div>
    </div>

    <!-- AUDIO NOTIFICATION -->
    <audio id="notifSound" src="https://upload.wikimedia.org/wikipedia/commons/3/34/Sound_Effect_-_Pop.ogg" preload="auto"></audio>

    <script>
        // ------------------------- STATE -------------------------
        let currentChatUserId = null;
        let lastMessageId = 0;
        let isPolling = false;
        let myUserId = <?php echo $_SESSION['user_id']; ?>;

        // ------------------------- UTILS -------------------------
        function formatTime(dateStr) {
            const date = new Date(dateStr);
            const now = new Date();
            const isToday = date.toDateString() === now.toDateString();
            const isYesterday = new Date(now - 86400000).toDateString() === date.toDateString();
            
            const time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            
            if (isToday) return time;
            if (isYesterday) return 'Yesterday ' + time;
            return date.toLocaleDateString();
        }

        function formatLastSeen(dateStr) {
            if (!dateStr) return 'Offline';
            const date = new Date(dateStr + 'Z'); // Treat as UTC
            // Convert to local time for display
            const localDate = new Date(date.getTime() + (new Date().getTimezoneOffset() * -60000) * -1); 
            // Simple logic for UTC mismatch fix depending on server config, usually just:
            const d = new Date(dateStr);
            
            return `Last seen ${formatTime(dateStr)}`;
        }

        async function api(action, data = {}) {
            const formData = new FormData();
            formData.append('api', action);
            for (const key in data) formData.append(key, data[key]);
            
            try {
                const res = await fetch('', { method: 'POST', body: formData });
                return await res.json();
            } catch (e) {
                console.error("API Error", e);
                return { status: 'error' };
            }
        }

        // ------------------------- CORE -------------------------

        async function logout() {
            await api('logout');
            window.location.reload();
        }

        async function updateStatus() {
            await api('update_status');
        }

        async function loadUsers() {
            const res = await api('get_users');
            if (res.status === 'success') {
                const list = document.getElementById('userList');
                // Don't redraw completely to keep scroll position if possible, 
                // but for simplicity we rebuild string and update innerHTML 
                // ONLY if data changed (naive diffing)
                
                let html = '';
                if (res.data.length === 0) {
                    html = '<div class="p-4 text-center text-gray-500">No other users found.</div>';
                }

                res.data.forEach(u => {
                    const activeClass = (currentChatUserId == u.id) ? 'bg-gray-200' : 'hover:bg-gray-50';
                    const lastMsg = u.last_msg ? (u.last_msg.length > 25 ? u.last_msg.substring(0,25) + '...' : u.last_msg) : '<i>No messages</i>';
                    const time = u.last_msg_time ? formatTime(u.last_msg_time) : '';
                    const unreadBadge = u.unread_count > 0 
                        ? `<span class="bg-green-500 text-white rounded-full h-5 w-5 flex items-center justify-center text-xs font-bold">${u.unread_count}</span>` 
                        : '';
                    const onlineDot = u.status === 'online' 
                        ? '<div class="absolute bottom-0 right-0 w-3 h-3 bg-green-500 border-2 border-white rounded-full"></div>' 
                        : '';

                    html += `
                        <div onclick="openChat(${u.id})" class="flex items-center p-3 cursor-pointer border-b border-gray-100 ${activeClass} transition">
                            <div class="relative w-12 h-12 mr-3 shrink-0">
                                <div class="w-full h-full rounded-full bg-gray-300 flex items-center justify-center text-white text-xl">
                                    <i class="fas fa-user"></i>
                                </div>
                                ${onlineDot}
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="flex justify-between items-baseline mb-1">
                                    <h3 class="font-medium text-gray-900 truncate">${u.name}</h3>
                                    <span class="text-xs text-gray-400 shrink-0">${time}</span>
                                </div>
                                <div class="flex justify-between items-center">
                                    <p class="text-sm text-gray-500 truncate w-32">${lastMsg}</p>
                                    ${unreadBadge}
                                </div>
                            </div>
                        </div>
                    `;
                });
                
                // Simple DOM Diff to prevent flickering
                if (list.innerHTML !== html) {
                    list.innerHTML = html;
                    // Play sound if unread count increased? (Complex logic, skipped for single file simplicity)
                }
            }
        }

        async function openChat(userId) {
            currentChatUserId = userId;
            lastMessageId = 0; // Reset for new chat
            
            // UI Toggle
            document.getElementById('emptyState').classList.add('hidden');
            document.getElementById('activeChat').classList.remove('hidden');
            document.getElementById('messagesContainer').innerHTML = '<div class="text-center p-4 text-gray-400 text-sm">Loading messages...</div>';
            
            // Mobile: Hide sidebar
            if (window.innerWidth < 768) {
                document.getElementById('sidebar').classList.add('hidden');
                document.getElementById('chatArea').classList.remove('hidden');
            }

            await loadMessages(true); // Full load
            markRead(userId);
        }

        function closeChat() {
            currentChatUserId = null;
            document.getElementById('sidebar').classList.remove('hidden');
            document.getElementById('chatArea').classList.add('hidden');
            // On desktop this logic is handled by CSS media queries mostly, but JS reset helps
        }

        async function loadMessages(fullLoad = false) {
            if (!currentChatUserId) return;

            const res = await api('get_messages', { 
                chat_user_id: currentChatUserId,
                last_message_id: lastMessageId
            });

            if (res.status === 'success') {
                const container = document.getElementById('messagesContainer');
                
                // Update Header
                document.getElementById('chatUserName').textContent = res.data.user.name;
                const statusText = res.data.user.status === 'online' 
                    ? 'Online' 
                    : formatLastSeen(res.data.user.last_seen);
                document.getElementById('chatUserStatus').textContent = statusText;

                // Handle Messages
                if (fullLoad) container.innerHTML = '';
                
                if (res.data.messages.length > 0) {
                    let html = '';
                    res.data.messages.forEach(msg => {
                        const isMe = msg.sender_id == myUserId;
                        const align = isMe ? 'justify-end' : 'justify-start';
                        const bg = isMe ? 'bg-[#d9fdd3]' : 'bg-white';
                        // Check marks for me
                        const checks = isMe 
                            ? `<span class="ml-1 text-[10px] ${msg.is_read == 1 ? 'text-blue-500' : 'text-gray-500'}"><i class="fas fa-check-double"></i></span>` 
                            : '';

                        html += `
                            <div class="flex ${align} mb-1 group">
                                <div class="${bg} rounded-lg shadow-sm px-3 py-1 max-w-[80%] md:max-w-[60%] relative text-sm break-words">
                                    <span class="text-gray-800">${msg.message}</span>
                                    <div class="text-[10px] text-gray-500 text-right mt-1 flex items-center justify-end leading-none">
                                        ${msg.time_formatted} ${checks}
                                    </div>
                                </div>
                            </div>
                        `;
                        lastMessageId = Math.max(lastMessageId, msg.id);
                    });
                    
                    if (fullLoad) {
                        container.innerHTML = html;
                        scrollToBottom();
                    } else {
                        // Append and scroll
                        const div = document.createElement('div');
                        div.innerHTML = html;
                        while(div.firstChild) container.appendChild(div.firstChild);
                        scrollToBottom();
                        // Play sound for incoming
                        if (res.data.messages.some(m => m.receiver_id == myUserId)) {
                            document.getElementById('notifSound').play().catch(e=>{});
                        }
                    }
                    
                    if (!isMeSender(res.data.messages)) {
                         markRead(currentChatUserId);
                    }
                }
            }
        }

        function isMeSender(msgs) {
            // Helper to check if the last batch of messages were all from me (no need to mark read)
            return msgs.every(m => m.sender_id == myUserId);
        }

        async function sendMessage() {
            const input = document.getElementById('messageInput');
            const msg = input.value.trim();
            if (!msg || !currentChatUserId) return;

            // Optimistic UI update could go here, but strict polling is safer for sync
            input.value = '';
            
            await api('send_message', {
                receiver_id: currentChatUserId,
                message: msg
            });
            
            // Immediate fetch
            loadMessages(); 
            // Also refresh user list to move thread to top
            loadUsers();
        }

        async function markRead(senderId) {
            await api('mark_read', { sender_id: senderId });
        }

        function scrollToBottom() {
            const container = document.getElementById('messagesContainer');
            container.scrollTop = container.scrollHeight;
        }

        // Enter key to send
        document.getElementById('messageInput').addEventListener('keypress', function (e) {
            if (e.key === 'Enter') sendMessage();
        });

        // ------------------------- POLLING -------------------------
        
        // Poll Messages (2s)
        setInterval(() => {
            if (currentChatUserId) loadMessages();
        }, 2000);

        // Poll Users & Heartbeat (5s)
        setInterval(() => {
            loadUsers();
            updateStatus();
        }, 5000);

        // Initial Load
        loadUsers();
        updateStatus();

        // Responsive handling on resize
        window.addEventListener('resize', () => {
            if (window.innerWidth >= 768) {
                document.getElementById('sidebar').classList.remove('hidden');
                document.getElementById('chatArea').classList.remove('hidden'); // Ensure chat area is visible on desktop
                if (!currentChatUserId) {
                    document.getElementById('activeChat').classList.add('hidden');
                    document.getElementById('emptyState').classList.remove('hidden');
                } else {
                     document.getElementById('activeChat').classList.remove('hidden');
                     document.getElementById('emptyState').classList.add('hidden');
                }
            } else {
                // Mobile
                if (currentChatUserId) {
                    document.getElementById('sidebar').classList.add('hidden');
                } else {
                    document.getElementById('chatArea').classList.add('hidden');
                }
            }
        });

    </script>
<?php endif; ?>
</body>
</html>