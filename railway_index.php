<?php
// index.php - Roteador principal para Railway

// Carregar variáveis de ambiente do Railway
if (file_exists('.env')) {
    $lines = file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
}

// Roteamento simples
$request = $_SERVER['REQUEST_URI'];
$path = parse_url($request, PHP_URL_PATH);

// Remove query string
$path = strtok($path, '?');

// Roteamento
switch ($path) {
    case '/':
    case '/index.html':
        // Servir a interface principal
        readfile('index.html');
        break;
        
    case '/api/auth':
        include 'api/auth.php';
        break;
        
    case '/api/upload':
        include 'api/upload.php';
        break;
        
    case '/api/files':
        include 'api/files.php';
        break;
        
    case '/api/folders':
        include 'api/folders.php';
        break;
        
    case '/api/stats':
        include 'api/stats.php';
        break;
        
    case '/api/search':
        include 'api/search.php';
        break;
        
    case (preg_match('/^\/api\/download\/(\d+)$/', $path, $matches) ? true : false):
        $_GET['id'] = $matches[1];
        include 'api/download.php';
        break;
        
    case (preg_match('/^\/api\/delete\/(\d+)$/', $path, $matches) ? true : false):
        $_GET['id'] = $matches[1];
        include 'api/delete.php';
        break;
        
    case '/install':
    case '/install/':
        include 'install/install.php';
        break;
        
    default:
        // Tentar servir arquivo estático
        $file = __DIR__ . $path;
        if (file_exists($file) && is_file($file)) {
            // Determinar content type
            $extension = pathinfo($file, PATHINFO_EXTENSION);
            $content_types = [
                'css' => 'text/css',
                'js' => 'application/javascript',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'gif' => 'image/gif',
                'svg' => 'image/svg+xml',
                'html' => 'text/html',
                'htm' => 'text/html'
            ];
            
            if (isset($content_types[$extension])) {
                header('Content-Type: ' . $content_types[$extension]);
            }
            
            readfile($file);
        } else {
            // 404
            http_response_code(404);
            echo '404 - Page Not Found';
        }
        break;
}
?>