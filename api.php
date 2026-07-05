<?php
header('Content-Type: application/json; charset=utf-8');

define('DATA_FILE', __DIR__ . '/data.json');
define('RECORDINGS_DIR', __DIR__ . '/recordings');
define('UPLOAD_PASSWORD', 'YnuSb2026!');

$ALLOWED_EXTENSIONS = ['mp3', 'wav', 'm4a', 'ogg', 'webm'];

$AUDIO_SIGNATURES = [
    'mp3' => [
        [0xFF, 0xFB],
        [0xFF, 0xFA],
        [0xFF, 0xF3],
        [0xFF, 0xF2],
        [0x49, 0x44, 0x33],
    ],
    'wav' => [
        [0x52, 0x49, 0x46, 0x46],
    ],
    'ogg' => [
        [0x4F, 0x67, 0x67, 0x53],
    ],
    'm4a' => [
        [0x00, 0x00, 0x00],
    ],
    'webm' => [
        [0x1A, 0x45, 0xDF, 0xA3],
    ],
];

if (!file_exists(RECORDINGS_DIR)) {
    mkdir(RECORDINGS_DIR, 0755, true);
}

if (!file_exists(DATA_FILE)) {
    file_put_contents(DATA_FILE, '[]');
}

function normalizeRecording($recording) {
    if (!isset($recording['concert']) || trim($recording['concert']) === '') {
        $recording['concert'] = '未分類';
    }
    if (!isset($recording['note'])) {
        $recording['note'] = '';
    }
    return $recording;
}

function loadData() {
    $fp = fopen(DATA_FILE, 'r');
    if (flock($fp, LOCK_SH)) {
        $json = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        $data = json_decode($json, true) ?: [];
        return array_map('normalizeRecording', $data);
    }
    fclose($fp);
    return [];
}

function saveData($data) {
    $fp = fopen(DATA_FILE, 'c+');
    if (flock($fp, LOCK_EX)) {
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

function generateId() {
    return bin2hex(random_bytes(16));
}

function checkAuth() {
    $password = $_POST['password'] ?? $_GET['password'] ?? '';
    if ($password !== UPLOAD_PASSWORD) {
        http_response_code(401);
        echo json_encode(['error' => 'パスワードが正しくありません']);
        exit;
    }
}

function validateAudioFile($filepath, $ext) {
    global $AUDIO_SIGNATURES;
    
    if (!isset($AUDIO_SIGNATURES[$ext])) {
        return false;
    }
    
    $handle = fopen($filepath, 'rb');
    if (!$handle) {
        return false;
    }
    
    $header = fread($handle, 12);
    fclose($handle);
    
    if ($header === false || strlen($header) < 2) {
        return false;
    }
    
    foreach ($AUDIO_SIGNATURES[$ext] as $signature) {
        $match = true;
        for ($i = 0; $i < count($signature); $i++) {
            if (!isset($header[$i]) || ord($header[$i]) !== $signature[$i]) {
                $match = false;
                break;
            }
        }
        if ($match) {
            return true;
        }
    }
    
    if ($ext === 'm4a') {
        if (strpos($header, 'ftyp') !== false) {
            return true;
        }
    }
    
    return false;
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        $concert = trim($_GET['concert'] ?? '');
        $data = loadData();

        if ($concert !== '') {
            $data = array_values(array_filter($data, function ($recording) use ($concert) {
                return $recording['concert'] === $concert;
            }));
        }

        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        break;

    case 'concerts':
        $data = loadData();
        $concerts = [];

        foreach ($data as $recording) {
            $name = trim($recording['concert']);
            if ($name === '') {
                $name = '未分類';
            }
            if (!isset($concerts[$name])) {
                $concerts[$name] = 0;
            }
            $concerts[$name]++;
        }

        $result = [];
        foreach ($concerts as $name => $count) {
            $result[] = ['concert' => $name, 'count' => $count];
        }

        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        break;

    case 'auth':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required']);
            exit;
        }
        $password = $_POST['password'] ?? '';
        if ($password === UPLOAD_PASSWORD) {
            echo json_encode(['success' => true]);
        } else {
            http_response_code(401);
            echo json_encode(['error' => 'パスワードが正しくありません']);
        }
        break;

    case 'upload':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required']);
            exit;
        }

        checkAuth();

        if (!isset($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['error' => 'ファイルがありません']);
            exit;
        }

        $file = $_FILES['audio'];
        
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $ALLOWED_EXTENSIONS)) {
            http_response_code(400);
            echo json_encode(['error' => '許可されていないファイル形式です（mp3, wav, m4a, ogg, webmのみ）']);
            exit;
        }

        if (!validateAudioFile($file['tmp_name'], $ext)) {
            http_response_code(400);
            echo json_encode(['error' => 'ファイルの内容が音声ファイルではありません']);
            exit;
        }

        $filename = generateId() . '.' . $ext;
        $filepath = RECORDINGS_DIR . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $filepath)) {
            http_response_code(500);
            echo json_encode(['error' => 'ファイルの保存に失敗しました']);
            exit;
        }

        $title = $_POST['title'] ?? pathinfo($file['name'], PATHINFO_FILENAME);
        $title = mb_substr(strip_tags($title), 0, 200);
        $concert = trim($_POST['concert'] ?? '');
        if ($concert === '') {
            $concert = '未分類';
        }
        $concert = mb_substr(strip_tags($concert), 0, 200);
        $note = mb_substr(strip_tags($_POST['note'] ?? ''), 0, 500);
        $date = date('Y/m/d');

        $recording = [
            'id' => generateId(),
            'title' => $title,
            'date' => $date,
            'concert' => $concert,
            'note' => $note,
            'file' => 'recordings/' . $filename
        ];

        $data = loadData();
        array_unshift($data, $recording);
        saveData($data);

        echo json_encode($recording, JSON_UNESCAPED_UNICODE);
        break;

    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required']);
            exit;
        }

        checkAuth();

        $id = $_GET['id'] ?? '';
        if (empty($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) {
            http_response_code(400);
            echo json_encode(['error' => '無効なIDです']);
            exit;
        }

        $data = loadData();
        $found = false;
        
        foreach ($data as $key => $recording) {
            if ($recording['id'] === $id) {
                $filename = basename($recording['file']);
                $filepath = RECORDINGS_DIR . '/' . $filename;
                
                if (file_exists($filepath) && strpos(realpath($filepath), realpath(RECORDINGS_DIR)) === 0) {
                    unlink($filepath);
                }
                unset($data[$key]);
                $found = true;
                break;
            }
        }

        if (!$found) {
            http_response_code(404);
            echo json_encode(['error' => '録音が見つかりません']);
            exit;
        }

        saveData(array_values($data));
        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => '不正なアクションです']);
        break;
}
