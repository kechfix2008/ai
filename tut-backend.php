<?php
session_start();

/* ================= BASIC CHECKS ================= */

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit("Unauthorized");
}

if (!isset($_POST['message'])) {
    http_response_code(400);
    exit("No message provided");
}

$message = trim($_POST['message']);
$subject = isset($_POST['subject']) ? trim($_POST['subject']) : "General";
$lesson  = isset($_POST['lesson']) ? trim($_POST['lesson']) : "";

$message = mb_substr($message, 0, 2000);

/* ================= LOAD CONFIG ================= */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';

if (!defined('OR_TOKEN') || !OR_TOKEN) {
    exit("CONFIG ERROR: Missing OR_TOKEN");
}

/* ================= SAFETY FILTER ================= */

$blocked = ["kill","suicide","self-harm","bomb","weapon","hack","ddos"];

foreach ($blocked as $bad) {
    if (stripos($message, $bad) !== false) {
        echo "I can only help with safe educational topics.";
        exit();
    }
}

/* ================= CHAT SESSION ================= */

if (empty($_SESSION['chat_id'])) {
    $title = mb_substr($message, 0, 80);
    if ($title === '') $title = "Chat " . date("Y-m-d H:i");

    $stmt = $conn->prepare("INSERT INTO chats (title) VALUES (?)");
    if ($stmt) {
        $stmt->bind_param("s", $title);
        if ($stmt->execute()) {
            $_SESSION['chat_id'] = $conn->insert_id;
        }
        $stmt->close();
    }
}

$chatId = intval($_SESSION['chat_id'] ?? 0);

if ($chatId <= 0) {
    exit("CHAT ERROR");
}

/* ================= AI PROMPT ================= */

$systemPrompt = "You are a programming tutor. Explain clearly with examples.";

$messages = [
    ["role" => "system", "content" => $systemPrompt],
    [
        "role" => "user",
        "content" => "Course: $subject\nLesson: $lesson\nQuestion: $message"
    ]
];

/* ================= API ================= */

$apiUrl = "https://openrouter.ai/api/v1/chat/completions";

$models = [
    "meta-llama/llama-3.2-3b-instruct:free",
    "google/gemma-7b-it"
];

$answer = null;
$lastError = null;
$response = null;

/* ================= TRY MODELS ================= */

foreach ($models as $model) {

    $payload = [
        "model" => $model,
        "messages" => $messages,
        "max_tokens" => 300
    ];

    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL, $apiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer " . OR_TOKEN,
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    /* IMPORTANT FOR SHARED HOSTING */
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        $lastError = "CURL ERROR: " . curl_error($ch);
        curl_close($ch);
        continue;
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        $lastError = "HTTP ERROR: $httpCode";
        continue;
    }

    $data = json_decode($response, true);

    if (!is_array($data)) {
        $lastError = "INVALID JSON RESPONSE";
        continue;
    }

    if (isset($data["choices"][0]["message"]["content"])) {
        $answer = $data["choices"][0]["message"]["content"];
        break;
    }

    $lastError = "NO CONTENT RETURNED";
}

/* ================= DEBUG BLOCK ================= */

if (!$answer) {
    echo "DEBUG ERROR:\n";
    echo $lastError . "\n\n";
    echo "RAW RESPONSE:\n";
    echo $response;
    exit();
}

/* ================= CLEAN OUTPUT ================= */

$cleanAnswer = trim($answer);

/* ================= SAVE CHAT ================= */

$stmt = $conn->prepare("INSERT INTO messages (chat_id, sender, content) VALUES (?,?,?)");

if ($stmt) {
    $sender = 'user';
    $stmt->bind_param("iss", $chatId, $sender, $message);
    $stmt->execute();

    $sender = 'bot';
    $stmt->bind_param("iss", $chatId, $sender, $cleanAnswer);
    $stmt->execute();

    $stmt->close();
}

/* ================= OUTPUT ================= */

header('Content-Type: text/plain; charset=utf-8');
echo $cleanAnswer;
exit();
