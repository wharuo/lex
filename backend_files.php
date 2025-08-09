<?php
// config/database.php
class Database {
    private $host = 'localhost';
    private $db_name = 'escola_fileserver';
    private $username = 'root';
    private $password = '';
    public $conn;

    public function getConnection() {
        $this->conn = null;
        try {
            $this->conn = new PDO("mysql:host=" . $this->host . ";dbname=" . $this->db_name, 
                                  $this->username, $this->password);
            $this->conn->exec("set names utf8");
        } catch(PDOException $exception) {
            echo "Connection error: " . $exception->getMessage();
        }
        return $this->conn;
    }
}

// config/kaits_api.php
class KaitsAPI {
    private $api_url = 'https://api.kaits.com.br'; // URL da API do Kaits
    private $api_token = 'SEU_TOKEN_AQUI';
    
    public function authenticate($username, $password) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->api_url . '/auth/login');
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'username' => $username,
            'password' => $password
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->api_token
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        
        $response = curl_exec($ch);
        curl_close($ch);
        
        return json_decode($response, true);
    }
    
    public function getUserData($user_id) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->api_url . '/users/' . $user_id);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $this->api_token
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        
        $response = curl_exec($ch);
        curl_close($ch);
        
        return json_decode($response, true);
    }
    
    public function getClassData($class_id) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->api_url . '/classes/' . $class_id);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $this->api_token
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        
        $response = curl_exec($ch);
        curl_close($ch);
        
        return json_decode($response, true);
    }
}

// api/auth.php
<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

require_once '../config/database.php';
require_once '../config/kaits_api.php';

session_start();

$database = new Database();
$db = $database->getConnection();
$kaits = new KaitsAPI();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';
    
    // Autenticar com Kaits
    $kaits_response = $kaits->authenticate($username, $password);
    
    if ($kaits_response && $kaits_response['success']) {
        $user_data = $kaits->getUserData($kaits_response['user_id']);
        
        // Salvar sessão
        $_SESSION['user_id'] = $user_data['id'];
        $_SESSION['user_name'] = $user_data['name'];
        $_SESSION['user_role'] = $user_data['role'];
        $_SESSION['user_class'] = $user_data['class'] ?? '';
        
        // Verificar se usuário existe no banco local, senão criar
        $stmt = $db->prepare("SELECT id FROM users WHERE kaits_id = ?");
        $stmt->execute([$user_data['id']]);
        
        if (!$stmt->fetch()) {
            $stmt = $db->prepare("INSERT INTO users (kaits_id, name, email, role, class_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $user_data['id'],
                $user_data['name'],
                $user_data['email'],
                $user_data['role'],
                $user_data['class']
            ]);
        }
        
        echo json_encode([
            'success' => true,
            'user' => [
                'id' => $user_data['id'],
                'name' => $user_data['name'],
                'role' => $user_data['role'],
                'class' => $user_data['class'] ?? '',
                'initials' => getInitials($user_data['name'])
            ]
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Usuário ou senha inválidos'
        ]);
    }
}

function getInitials($name) {
    $words = explode(' ', $name);
    $initials = '';
    foreach ($words as $word) {
        if (strlen($word) > 0) {
            $initials .= strtoupper($word[0]);
        }
        if (strlen($initials) >= 2) break;
    }
    return $initials;
}
?>

<?php
// api/upload.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $upload_dir = '../uploads/';
    $current_path = $_POST['path'] ?? '/';
    $description = $_POST['description'] ?? '';
    
    // Criar diretório se não existir
    $full_path = $upload_dir . ltrim($current_path, '/');
    if (!is_dir($full_path)) {
        mkdir($full_path, 0755, true);
    }
    
    $uploaded_files = [];
    $errors = [];
    
    foreach ($_FILES['files']['tmp_name'] as $key => $tmp_name) {
        $file_name = $_FILES['files']['name'][$key];
        $file_size = $_FILES['files']['size'][$key];
        $file_type = $_FILES['files']['type'][$key];
        
        // Validações
        if (!validateFileType($file_name, $file_type)) {
            $errors[] = "$file_name: Tipo de arquivo não permitido";
            continue;
        }
        
        if ($file_size > 100 * 1024 * 1024) { // 100MB
            $errors[] = "$file_name: Arquivo muito grande (máx. 100MB)";
            continue;
        }
        
        // Gerar nome único
        $file_extension = pathinfo($file_name, PATHINFO_EXTENSION);
        $unique_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file_name);
        $destination = $full_path . '/' . $unique_name;
        
        if (move_uploaded_file($tmp_name, $destination)) {
            // Salvar no banco
            $stmt = $db->prepare("INSERT INTO files (name, original_name, path, size, mime_type, uploader_id, description, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $unique_name,
                $file_name,
                $current_path,
                $file_size,
                $file_type,
                $_SESSION['user_id'],
                $description
            ]);
            
            $uploaded_files[] = [
                'id' => $db->lastInsertId(),
                'name' => $file_name,
                'size' => formatFileSize($file_size),
                'type' => $file_extension
            ];
        } else {
            $errors[] = "$file_name: Erro ao fazer upload";
        }
    }
    
    echo json_encode([
        'success' => count($uploaded_files) > 0,
        'uploaded_files' => $uploaded_files,
        'errors' => $errors
    ]);
}

function validateFileType($filename, $mime_type) {
    $allowed_extensions = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'gif', 'mp4', 'mp3', 'txt'];
    $allowed_mimes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
        'image/gif',
        'video/mp4',
        'audio/mpeg',
        'audio/mp3',
        'text/plain'
    ];
    
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    
    return in_array($extension, $allowed_extensions) || in_array($mime_type, $allowed_mimes);
}

function formatFileSize($bytes) {
    if ($bytes == 0) return '0 Bytes';
    $k = 1024;
    $sizes = ['Bytes', 'KB', 'MB', 'GB'];
    $i = floor(log($bytes) / log($k));
    return round($bytes / pow($k, $i), 2) . ' ' . $sizes[$i];
}
?>

<?php
// api/files.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

$path = $_GET['path'] ?? '/';
$user_role = $_SESSION['user_role'];
$user_class = $_SESSION['user_class'];

// Construir query baseada no papel do usuário
$sql = "SELECT f.*, u.name as uploader_name FROM files f 
        JOIN users u ON f.uploader_id = u.kaits_id 
        WHERE f.path = ?";

$params = [$path];

// Alunos só veem arquivos da sua turma ou públicos
if ($user_role === 'aluno') {
    $sql .= " AND (f.path LIKE ? OR f.path LIKE '/biblioteca%' OR f.uploader_id = ?)";
    $params[] = "/%" . $user_class . "%";
    $params[] = $_SESSION['user_id'];
}

$sql .= " ORDER BY f.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$files = $stmt->fetchAll(PDO::FETCH_ASSOC);

$file_list = [];
foreach ($files as $file) {
    $file_list[] = [
        'id' => $file['id'],
        'name' => $file['original_name'],
        'type' => pathinfo($file['original_name'], PATHINFO_EXTENSION),
        'size' => formatFileSize($file['size']),
        'path' => $file['path'],
        'uploadDate' => date('Y-m-d', strtotime($file['created_at'])),
        'uploader' => $file['uploader_name'],
        'description' => $file['description'],
        'canDelete' => ($user_role === 'admin' || $user_role === 'professor' || $file['uploader_id'] == $_SESSION['user_id'])
    ];
}

echo json_encode([
    'success' => true,
    'files' => $file_list
]);
?>

<?php
// api/download.php
require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo "Não autorizado";
    exit;
}

$file_id = $_GET['id'] ?? 0;

$database = new Database();
$db = $database->getConnection();

$stmt = $db->prepare("SELECT * FROM files WHERE id = ?");
$stmt->execute([$file_id]);
$file = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$file) {
    http_response_code(404);
    echo "Arquivo não encontrado";
    exit;
}

// Verificar permissões
$user_role = $_SESSION['user_role'];
$user_class = $_SESSION['user_class'];

if ($user_role === 'aluno') {
    $allowed = false;
    
    // Verificar se é arquivo da turma do aluno
    if (strpos($file['path'], $user_class) !== false) {
        $allowed = true;
    }
    
    // Verificar se é arquivo da biblioteca
    if (strpos($file['path'], '/biblioteca') === 0) {
        $allowed = true;
    }
    
    // Verificar se é arquivo próprio do aluno
    if ($file['uploader_id'] == $_SESSION['user_id']) {
        $allowed = true;
    }
    
    if (!$allowed) {
        http_response_code(403);
        echo "Sem permissão para acessar este arquivo";
        exit;
    }
}

$file_path = '../uploads/' . ltrim($file['path'], '/') . '/' . $file['name'];

if (!file_exists($file_path)) {
    http_response_code(404);
    echo "Arquivo físico não encontrado";
    exit;
}

// Registrar download
$stmt = $db->prepare("INSERT INTO downloads (file_id, user_id, downloaded_at) VALUES (?, ?, NOW())");
$stmt->execute([$file_id, $_SESSION['user_id']]);

// Fazer download
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $file['original_name'] . '"');
header('Content-Length: ' . filesize($file_path));
readfile($file_path);
?>

<?php
// api/delete.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: DELETE');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$file_id = $_GET['id'] ?? 0;
$user_role = $_SESSION['user_role'];

$database = new Database();
$db = $database->getConnection();

$stmt = $db->prepare("SELECT * FROM files WHERE id = ?");
$stmt->execute([$file_id]);
$file = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$file) {
    echo json_encode(['success' => false, 'message' => 'Arquivo não encontrado']);
    exit;
}

// Verificar permissões
$can_delete = false;
if ($user_role === 'admin' || $user_role === 'professor') {
    $can_delete = true;
} elseif ($file['uploader_id'] == $_SESSION['user_id']) {
    $can_delete = true;
}

if (!$can_delete) {
    echo json_encode(['success' => false, 'message' => 'Sem permissão para excluir este arquivo']);
    exit;
}

// Excluir arquivo físico
$file_path = '../uploads/' . ltrim($file['path'], '/') . '/' . $file['name'];
if (file_exists($file_path)) {
    unlink($file_path);
}

// Excluir do banco
$stmt = $db->prepare("DELETE FROM files WHERE id = ?");
$success = $stmt->execute([$file_id]);

echo json_encode([
    'success' => $success,
    'message' => $success ? 'Arquivo excluído com sucesso' : 'Erro ao excluir arquivo'
]);
?>

<?php
// install/database.sql
/*
CREATE DATABASE escola_fileserver;
USE escola_fileserver;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kaits_id VARCHAR(50) UNIQUE NOT NULL,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    role ENUM('aluno', 'professor', 'admin') NOT NULL,
    class_id VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE files (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    path VARCHAR(500) NOT NULL,
    size BIGINT NOT NULL,
    mime_type VARCHAR(100),
    uploader_id VARCHAR(50) NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_path (path),
    INDEX idx_uploader (uploader_id),
    FOREIGN KEY (uploader_id) REFERENCES users(kaits_id) ON DELETE CASCADE
);

CREATE TABLE folders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    path VARCHAR(500) NOT NULL,
    parent_path VARCHAR(500),
    creator_id VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_path (path),
    INDEX idx_parent (parent_path),
    FOREIGN KEY (creator_id) REFERENCES users(kaits_id) ON DELETE CASCADE
);

CREATE TABLE downloads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    file_id INT NOT NULL,
    user_id VARCHAR(50) NOT NULL,
    downloaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    ip_address VARCHAR(45),
    user_agent TEXT,
    INDEX idx_file (file_id),
    INDEX idx_user (user_id),
    INDEX idx_date (downloaded_at),
    FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(kaits_id) ON DELETE CASCADE
);

CREATE TABLE user_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(50) NOT NULL,
    session_token VARCHAR(255) NOT NULL,
    expires_at TIMESTAMP NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token (session_token),
    INDEX idx_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(kaits_id) ON DELETE CASCADE
);

CREATE TABLE system_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(50),
    action VARCHAR(100) NOT NULL,
    description TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user (user_id),
    INDEX idx_action (action),
    INDEX idx_date (created_at)
);

-- Inserir dados iniciais
INSERT INTO folders (name, path, parent_path, creator_id) VALUES
('Biblioteca Digital', '/biblioteca', '/', 'system'),
('6º Ano A', '/6a', '/', 'system'),
('Inglês', '/6a/ingles', '/6a', 'system'),
('Matemática', '/6a/matematica', '/6a', 'system'),
('Ciências', '/6a/ciencias', '/6a', 'system'),
('6º Ano B', '/6b', '/', 'system'),
('7º Ano A', '/7a', '/', 'system'),
('Material dos Professores', '/professores', '/', 'system');
*/
?>

<?php
// api/folders.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Listar pastas
    $user_role = $_SESSION['user_role'];
    $user_class = $_SESSION['user_class'];
    
    $sql = "SELECT * FROM folders WHERE 1=1";
    $params = [];
    
    // Filtrar pastas baseado no papel do usuário
    if ($user_role === 'aluno') {
        $sql .= " AND (path = '/' OR path LIKE ? OR path = '/biblioteca' OR path LIKE '/biblioteca/%' OR path = '/meus-arquivos')";
        $params[] = "/%" . $user_class . "%";
    }
    
    $sql .= " ORDER BY path ASC";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $folders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'folders' => $folders
    ]);
    
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Criar nova pasta
    $input = json_decode(file_get_contents('php://input'), true);
    $folder_name = $input['name'] ?? '';
    $parent_path = $input['parent_path'] ?? '/';
    
    if (empty($folder_name)) {
        echo json_encode(['success' => false, 'message' => 'Nome da pasta é obrigatório']);
        exit;
    }
    
    // Sanitizar nome da pasta
    $folder_name = preg_replace('/[^a-zA-Z0-9\s\-_]/', '', $folder_name);
    $folder_slug = strtolower(str_replace(' ', '-', $folder_name));
    $new_path = rtrim($parent_path, '/') . '/' . $folder_slug;
    
    // Verificar se pasta já existe
    $stmt = $db->prepare("SELECT id FROM folders WHERE path = ?");
    $stmt->execute([$new_path]);
    
    if ($stmt->fetch()) {
        echo json_encode(['success' => false, 'message' => 'Pasta já existe']);
        exit;
    }
    
    // Criar pasta no banco
    $stmt = $db->prepare("INSERT INTO folders (name, path, parent_path, creator_id, created_at) VALUES (?, ?, ?, ?, NOW())");
    $success = $stmt->execute([$folder_name, $new_path, $parent_path, $_SESSION['user_id']]);
    
    if ($success) {
        // Criar pasta física
        $upload_dir = '../uploads/' . ltrim($new_path, '/');
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        
        // Log da ação
        logSystemAction($_SESSION['user_id'], 'CREATE_FOLDER', "Pasta criada: $folder_name ($new_path)", $db);
        
        echo json_encode([
            'success' => true,
            'folder' => [
                'id' => $db->lastInsertId(),
                'name' => $folder_name,
                'path' => $new_path,
                'parent_path' => $parent_path
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Erro ao criar pasta']);
    }
}

function logSystemAction($user_id, $action, $description, $db) {
    $stmt = $db->prepare("INSERT INTO system_logs (user_id, action, description, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->execute([$user_id, $action, $description, $_SERVER['REMOTE_ADDR'] ?? '']);
}
?>

<?php
// api/stats.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] === 'aluno') {
    echo json_encode(['success' => false, 'message' => 'Sem permissão']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

// Total de arquivos
$stmt = $db->prepare("SELECT COUNT(*) as total FROM files");
$stmt->execute();
$total_files = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

// Tamanho total
$stmt = $db->prepare("SELECT SUM(size) as total_size FROM files");
$stmt->execute();
$total_size = $stmt->fetch(PDO::FETCH_ASSOC)['total_size'] ?? 0;

// Usuários ativos (que fizeram upload nos últimos 30 dias)
$stmt = $db->prepare("SELECT COUNT(DISTINCT uploader_id) as active_users FROM files WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
$stmt->execute();
$active_users = $stmt->fetch(PDO::FETCH_ASSOC)['active_users'];

// Uploads hoje
$stmt = $db->prepare("SELECT COUNT(*) as today_uploads FROM files WHERE DATE(created_at) = CURDATE()");
$stmt->execute();
$today_uploads = $stmt->fetch(PDO::FETCH_ASSOC)['today_uploads'];

// Downloads hoje
$stmt = $db->prepare("SELECT COUNT(*) as today_downloads FROM downloads WHERE DATE(downloaded_at) = CURDATE()");
$stmt->execute();
$today_downloads = $stmt->fetch(PDO::FETCH_ASSOC)['today_downloads'];

// Top 5 arquivos mais baixados
$stmt = $db->prepare("
    SELECT f.original_name, COUNT(d.id) as download_count 
    FROM files f 
    LEFT JOIN downloads d ON f.id = d.file_id 
    GROUP BY f.id 
    ORDER BY download_count DESC 
    LIMIT 5
");
$stmt->execute();
$top_files = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Arquivos por tipo
$stmt = $db->prepare("
    SELECT 
        CASE 
            WHEN mime_type LIKE 'image/%' THEN 'Imagens'
            WHEN mime_type LIKE 'video/%' THEN 'Vídeos'
            WHEN mime_type LIKE 'audio/%' THEN 'Áudios'
            WHEN mime_type IN ('application/pdf') THEN 'PDFs'
            WHEN mime_type LIKE '%document%' OR mime_type LIKE '%word%' THEN 'Documentos'
            ELSE 'Outros'
        END as file_type,
        COUNT(*) as count
    FROM files 
    GROUP BY file_type
    ORDER BY count DESC
");
$stmt->execute();
$files_by_type = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    'success' => true,
    'stats' => [
        'total_files' => $total_files,
        'total_size' => formatFileSize($total_size),
        'total_size_bytes' => $total_size,
        'active_users' => $active_users,
        'today_uploads' => $today_uploads,
        'today_downloads' => $today_downloads,
        'top_files' => $top_files,
        'files_by_type' => $files_by_type
    ]
]);

function formatFileSize($bytes) {
    if ($bytes == 0) return '0 Bytes';
    $k = 1024;
    $sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
    $i = floor(log($bytes) / log($k));
    return round($bytes / pow($k, $i), 2) . ' ' . $sizes[$i];
}
?>

<?php
// api/search.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once '../config/database.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$query = $_GET['q'] ?? '';
$file_type = $_GET['type'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

if (empty($query) && empty($file_type) && empty($date_from)) {
    echo json_encode(['success' => false, 'message' => 'Parâmetros de busca necessários']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

$sql = "SELECT f.*, u.name as uploader_name FROM files f 
        JOIN users u ON f.uploader_id = u.kaits_id 
        WHERE 1=1";

$params = [];

// Filtro por texto
if (!empty($query)) {
    $sql .= " AND (f.original_name LIKE ? OR f.description LIKE ? OR u.name LIKE ?)";
    $search_term = "%$query%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

// Filtro por tipo de arquivo
if (!empty($file_type)) {
    $sql .= " AND f.mime_type LIKE ?";
    $params[] = "%$file_type%";
}

// Filtro por data
if (!empty($date_from)) {
    $sql .= " AND DATE(f.created_at) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $sql .= " AND DATE(f.created_at) <= ?";
    $params[] = $date_to;
}

// Filtro baseado no papel do usuário
$user_role = $_SESSION['user_role'];
$user_class = $_SESSION['user_class'];

if ($user_role === 'aluno') {
    $sql .= " AND (f.path LIKE ? OR f.path LIKE '/biblioteca%' OR f.uploader_id = ?)";
    $params[] = "/%" . $user_class . "%";
    $params[] = $_SESSION['user_id'];
}

$sql .= " ORDER BY f.created_at DESC LIMIT 50";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$files = $stmt->fetchAll(PDO::FETCH_ASSOC);

$file_list = [];
foreach ($files as $file) {
    $file_list[] = [
        'id' => $file['id'],
        'name' => $file['original_name'],
        'type' => pathinfo($file['original_name'], PATHINFO_EXTENSION),
        'size' => formatFileSize($file['size']),
        'path' => $file['path'],
        'uploadDate' => date('Y-m-d', strtotime($file['created_at'])),
        'uploader' => $file['uploader_name'],
        'description' => $file['description'],
        'canDelete' => ($user_role === 'admin' || $user_role === 'professor' || $file['uploader_id'] == $_SESSION['user_id'])
    ];
}

echo json_encode([
    'success' => true,
    'files' => $file_list,
    'total' => count($file_list)
]);
?>

<?php
// .htaccess
/*
RewriteEngine On

# Redirecionar para HTTPS
RewriteCond %{HTTPS} off
RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]

# API Routes
RewriteRule ^api/auth/?$ api/auth.php [L]
RewriteRule ^api/upload/?$ api/upload.php [L]
RewriteRule ^api/files/?$ api/files.php [L]
RewriteRule ^api/download/([0-9]+)/?$ api/download.php?id=$1 [L]
RewriteRule ^api/delete/([0-9]+)/?$ api/delete.php?id=$1 [L]
RewriteRule ^api/folders/?$ api/folders.php [L]
RewriteRule ^api/stats/?$ api/stats.php [L]
RewriteRule ^api/search/?$ api/search.php [L]

# Proteger diretórios sensíveis
<Files "*.php">
    Order Allow,Deny
    Allow from all
</Files>

<Directory "config/">
    Order Deny,Allow
    Deny from all
</Directory>

<Directory "uploads/">
    Order Deny,Allow
    Deny from all
</Directory>

# Configurações de segurança
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options nosniff
    Header always set X-Frame-Options DENY
    Header always set X-XSS-Protection "1; mode=block"
    Header always set Strict-Transport-Security "max-age=63072000; includeSubDomains; preload"
    Header always set Content-Security-Policy "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'"
</IfModule>

# Limite de upload
php_value upload_max_filesize 100M
php_value post_max_size 100M
php_value max_execution_time 300
php_value max_input_time 300

# Cache para arquivos estáticos
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType text/css "access plus 1 month"
    ExpiresByType application/javascript "access plus 1 month"
    ExpiresByType image/png "access plus 1 month"
    ExpiresByType image/jpg "access plus 1 month"
    ExpiresByType image/jpeg "access plus 1 month"
    ExpiresByType image/gif "access plus 1 month"
</IfModule>
*/
?>

<?php
// install/install.php
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instalação - File Server Escola</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 800px; margin: 50px auto; padding: 20px; }
        .step { background: #f5f5f5; padding: 20px; margin: 20px 0; border-left: 4px solid #007cba; }
        .success { background: #d4edda; border-color: #28a745; color: #155724; }
        .error { background: #f8d7da; border-color: #dc3545; color: #721c24; }
        .warning { background: #fff3cd; border-color: #ffc107; color: #856404; }
        input, textarea { width: 100%; padding: 10px; margin: 5px 0; border: 1px solid #ddd; }
        button { background: #007cba; color: white; padding: 10px 20px; border: none; cursor: pointer; }
        button:hover { background: #005a8a; }
        .code-block { background: #f4f4f4; padding: 15px; font-family: monospace; border: 1px solid #ddd; margin: 10px 0; }
    </style>
</head>
<body>
    <h1>🚀 Instalação do File Server - Escola</h1>
    
    <?php
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['install'])) {
        $db_host = $_POST['db_host'] ?? 'localhost';
        $db_name = $_POST['db_name'] ?? 'escola_fileserver';
        $db_user = $_POST['db_user'] ?? '';
        $db_pass = $_POST['db_pass'] ?? '';
        $kaits_api_url = $_POST['kaits_api_url'] ?? '';
        $kaits_token = $_POST['kaits_token'] ?? '';
        
        try {
            // Conectar ao banco
            $pdo = new PDO("mysql:host=$db_host", $db_user, $db_pass);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            
            // Criar banco se não existir
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name`");
            $pdo->exec("USE `$db_name`");
            
            // Executar SQL de criação das tabelas
            $sql_file = file_get_contents('database.sql');
            $statements = explode(';', $sql_file);
            
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if (!empty($statement)) {
                    $pdo->exec($statement);
                }
            }
            
            // Criar arquivo de configuração
            $config_content = "<?php
class Database {
    private \$host = '$db_host';
    private \$db_name = '$db_name';
    private \$username = '$db_user';
    private \$password = '$db_pass';
    public \$conn;

    public function getConnection() {
        \$this->conn = null;
        try {
            \$this->conn = new PDO(\"mysql:host=\" . \$this->host . \";dbname=\" . \$this->db_name, 
                                  \$this->username, \$this->password);
            \$this->conn->exec(\"set names utf8\");
        } catch(PDOException \$exception) {
            echo \"Connection error: \" . \$exception->getMessage();
        }
        return \$this->conn;
    }
}

class KaitsAPI {
    private \$api_url = '$kaits_api_url';
    private \$api_token = '$kaits_token';
    
    // ... resto da classe
}
?>";
            
            file_put_contents('../config/database.php', $config_content);
            
            // Criar diretórios necessários
            $dirs = [
                '../uploads',
                '../uploads/biblioteca',
                '../uploads/6a',
                '../uploads/6a/ingles',
                '../uploads/6a/matematica',
                '../uploads/6b',
                '../uploads/7a',
                '../uploads/professores'
            ];
            
            foreach ($dirs as $dir) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
            }
            
            echo '<div class="step success"><h3>✅ Instalação Concluída!</h3><p>O sistema foi instalado com sucesso. Você pode acessar o file server agora.</p></div>';
            
        } catch (Exception $e) {
            echo '<div class="step error"><h3>❌ Erro na Instalação</h3><p>' . $e->getMessage() . '</p></div>';
        }
    } else {
    ?>
    
    <div class="step">
        <h3>📋 Pré-requisitos</h3>
        <ul>
            <li>PHP 7.4 ou superior</li>
            <li>MySQL 5.7 ou superior</li>
            <li>Extensões PHP: PDO, MySQL, cURL, GD</li>
            <li>Servidor web (Apache/Nginx)</li>
            <li>SSL configurado (recomendado)</li>
        </ul>
    </div>
    
    <form method="POST">
        <div class="step">
            <h3>🗄️ Configuração do Banco de Dados</h3>
            <label>Host do Banco:</label>
            <input type="text" name="db_host" value="localhost" required>
            
            <label>Nome do Banco:</label>
            <input type="text" name="db_name" value="escola_fileserver" required>
            
            <label>Usuário do Banco:</label>
            <input type="text" name="db_user" required>
            
            <label>Senha do Banco:</label>
            <input type="password" name="db_pass">
        </div>
        
        <div class="step">
            <h3>🔗 Configuração da API Kaits</h3>
            <label>URL da API Kaits:</label>
            <input type="url" name="kaits_api_url" placeholder="https://api.kaits.com.br" required>
            
            <label>Token de Acesso:</label>
            <input type="text" name="kaits_token" placeholder="Seu token de acesso da API Kaits" required>
        </div>
        
        <div class="step">
            <button type="submit" name="install">🚀 Instalar Sistema</button>
        </div>
    </form>
    
    <div class="step warning">
        <h3>⚠️ Importante</h3>
        <p>Certifique-se de que:</p>
        <ul>
            <li>O usuário do banco tem permissões para criar bancos e tabelas</li>
            <li>O diretório de uploads tem permissões de escrita (755)</li>
            <li>Você tem as credenciais corretas da API Kaits</li>
            <li>O SSL está configurado para segurança</li>
        </ul>
    </div>
    
    <?php } ?>
    
    <div class="step">
        <h3>📚 Próximos Passos</h3>
        <ol>
            <li>Configurar o domínio e SSL</li>
            <li>Configurar backup automático</li>
            <li>Testar integração com Kaits</li>
            <li>Criar usuários de teste</li>
            <li>Treinar a equipe da escola</li>
        </ol>
    </div>
    
    <div class="step">
        <h3>📞 Suporte</h3>
        <p>Em caso de dúvidas ou problemas:</p>
        <ul>
            <li>Verifique os logs do PHP e do servidor web</li>
            <li>Confirme as permissões dos diretórios</li>
            <li>Teste a conectividade com a API Kaits</li>
        </ul>
    </div>
</body>
</html>