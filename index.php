<?php
session_start();

// Configuration
$configFile = __DIR__ . '/config/settings.php';
$settingsPrefix = "<?php http_response_code(404); exit; __halt_compiler();\n";
$contentDir = __DIR__ . '/content/';
$allowedExtensions = [
    'html', 'htm', 'css', 'js', 'mjs',
    'json', 'webmanifest', 'xml', 'map', 'wasm',
    'svg', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico',
    'woff', 'woff2', 'ttf', 'otf',
    'md', 'mmd', 'mermaid', 'txt', 'env'
];
$acceptedFileTypes = '.' . implode(', .', $allowedExtensions);
$maxFileSize = 10 * 1024 * 1024; // 10MB

// Load configuration
function loadConfig() {
    global $configFile, $settingsPrefix;
    $legacyFile = __DIR__ . '/conf/config.json';
    $config = null;
    if (is_file($configFile)) {
        $contents = file_get_contents($configFile);
        $config = $contents === false ? null : json_decode(substr($contents, strlen($settingsPrefix)), true);
    }

    if (is_file($legacyFile) && empty($config['legacy_config_migrated'])) {
        $legacy = json_decode(file_get_contents($legacyFile), true);
        if (isset($legacy['password_hash']) || isset($legacy['password'])) {
            $legacy['legacy_config_migrated'] = true;
            if (saveConfig($legacy)) {
                @unlink($legacyFile);
            }
            $config = $legacy;
        } elseif ($config === null) {
            http_response_code(500);
            exit('Could not read the previous password settings.');
        }
    } elseif (!is_file($configFile)) {
        $config = ['password_hash' => password_hash('admin123', PASSWORD_DEFAULT)];
        saveConfig($config);
    }

    if (!isset($config['password_hash']) && !isset($config['password'])) {
        http_response_code(500);
        exit('Could not read the password settings.');
    }

    return $config;
}

function saveConfig($config) {
    global $configFile, $settingsPrefix;
    $directory = dirname($configFile);
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        return false;
    }

    $temporaryFile = $directory . '/settings-' . bin2hex(random_bytes(16)) . '.php';
    $contents = $settingsPrefix . json_encode($config, JSON_PRETTY_PRINT);
    if (file_put_contents($temporaryFile, $contents) === strlen($contents) && rename($temporaryFile, $configFile)) {
        return true;
    }

    if (is_file($temporaryFile)) {
        unlink($temporaryFile);
    }
    return false;
}

$config = loadConfig();

if (!is_dir($contentDir)) {
    mkdir($contentDir, 0755, true);
}

$path = $_GET['path'] ?? '';
$currentPath = is_string($path) ? trim($path, '/') : '';
$contentRoot = realpath($contentDir);
$currentDirectory = realpath($contentDir . $currentPath);
if ($contentRoot === false || $currentDirectory === false || !is_dir($currentDirectory) ||
    ($currentDirectory !== $contentRoot && strpos($currentDirectory, $contentRoot . DIRECTORY_SEPARATOR) !== 0)) {
    http_response_code(404);
    exit('Folder not found.');
}
$currentFullPath = $currentDirectory . DIRECTORY_SEPARATOR;

if (!isset($_SESSION['upload_token'])) {
    $_SESSION['upload_token'] = bin2hex(random_bytes(32));
}

// Handle login
if (isset($_POST['login'])) {
    $loginSuccess = false;
    
    // Check if using new hash system
    if (isset($config['password_hash'])) {
        $loginSuccess = password_verify($_POST['password'], $config['password_hash']);
    }
    // Fallback for plain text (temporary)
    elseif (isset($config['password'])) {
        if ($_POST['password'] === $config['password']) {
            $loginSuccess = true;
            // Upgrade to hash system
            $config['password_hash'] = password_hash($_POST['password'], PASSWORD_DEFAULT);
            unset($config['password']);
            saveConfig($config);
        }
    }
    
    if ($loginSuccess) {
        $_SESSION['logged_in'] = true;
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid password';
    }
}

// Handle logout
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// Handle folder creation
if (isset($_POST['create_folder']) && isset($_SESSION['logged_in'])) {
    if (isset($_POST['foldername']) && !empty($_POST['foldername'])) {
        $folderName = trim($_POST['foldername']);
        
        // Sanitize folder name
        $safeFolderName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $folderName);
        $folderPath = $currentFullPath . $safeFolderName;
        
        // Check if folder already exists
        if (file_exists($folderPath)) {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'Folder already exists'];
        } else {
            if (mkdir($folderPath, 0755, true)) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'Folder created successfully!'];
            } else {
                $_SESSION['message'] = ['type' => 'error', 'text' => 'Failed to create folder'];
            }
        }
    } else {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'No folder name specified'];
    }
    $redirectPath = $currentPath ? '?path=' . urlencode($currentPath) : 'index.php';
    header('Location: ' . $redirectPath);
    exit;
}

// Handle file/folder deletion
if (isset($_POST['delete']) && isset($_SESSION['logged_in'])) {
    if (isset($_POST['filename']) && !empty($_POST['filename'])) {
        $filename = $_POST['filename'];
        $isFolder = isset($_POST['is_folder']) && $_POST['is_folder'] === '1';
        
        // Security: Only allow deletion of files/folders in content directory
        // Prevent directory traversal attacks
        $safeName = basename($filename);
        $targetPath = $currentFullPath . $safeName;
        
        // Check if file/folder exists and is within content directory
        if (file_exists($targetPath) && strpos(realpath($targetPath), realpath($contentDir)) === 0) {
            if ($isFolder) {
                if (rmdir($targetPath)) {
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'Folder deleted successfully!'];
                } else {
                    $_SESSION['message'] = ['type' => 'error', 'text' => 'Failed to delete folder (make sure it\'s empty)'];
                }
            } else {
                if (unlink($targetPath)) {
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'File deleted successfully!'];
                } else {
                    $_SESSION['message'] = ['type' => 'error', 'text' => 'Failed to delete file'];
                }
            }
        } else {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'File/folder not found or access denied'];
        }
    } else {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'No filename specified'];
    }
    $redirectPath = $currentPath ? '?path=' . urlencode($currentPath) : 'index.php';
    header('Location: ' . $redirectPath);
    exit;
}

// Handle password change
if (isset($_POST['change_password']) && isset($_SESSION['logged_in'])) {
    if (isset($_POST['current_password']) && isset($_POST['new_password']) && isset($_POST['confirm_password'])) {
        $currentPassword = $_POST['current_password'];
        $newPassword = $_POST['new_password'];
        $confirmPassword = $_POST['confirm_password'];
        
        // Verify current password
        if (password_verify($currentPassword, $config['password_hash'])) {
            // Check if new passwords match
            if ($newPassword === $confirmPassword) {
                // Check password length
                if (strlen($newPassword) >= 6) {
                    // Update password in config
                    $config['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
                    $_SESSION['message'] = saveConfig($config)
                        ? ['type' => 'success', 'text' => 'Password changed successfully!']
                        : ['type' => 'error', 'text' => 'Could not save the password settings.'];
                } else {
                    $_SESSION['message'] = ['type' => 'error', 'text' => 'New password must be at least 6 characters long'];
                }
            } else {
                $_SESSION['message'] = ['type' => 'error', 'text' => 'New passwords do not match'];
            }
        } else {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'Current password is incorrect'];
        }
    } else {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'All fields are required'];
    }
    header('Location: index.php?settings=1');
    exit;
}

function uploadResponse($status, $result) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (isset($_GET['file_api'])) {
    require __DIR__ . '/file-manager.php';
    handleFileManager($contentRoot, $allowedExtensions, dirname($configFile) . '/upload.lock');
}

// Handle one file from the browser's upload queue.
if (isset($_POST['upload'])) {
    $token = $_POST['upload_token'] ?? '';
    if (!isset($_SESSION['logged_in']) || !is_string($token) || !hash_equals($_SESSION['upload_token'], $token)) {
        uploadResponse(403, ['message' => 'Sign in again before uploading.']);
    }

    $file = $_FILES['file'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        uploadResponse(400, ['message' => 'The server did not receive the file. Check the upload size limits.']);
    }

    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
    $extension = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        uploadResponse(400, ['message' => 'File type not allowed.']);
    }
    if ($file['size'] > $maxFileSize) {
        uploadResponse(400, ['message' => 'File size exceeds the 10 MB limit.']);
    }

    $lock = @fopen(dirname($configFile) . '/upload.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        uploadResponse(500, ['message' => 'Could not lock the upload directory.']);
    }

    $destination = $currentFullPath . $safeName;
    $overwrite = $_POST['overwrite'] ?? '';
    if (is_link($destination) || (file_exists($destination) && !is_file($destination))) {
        uploadResponse(409, ['message' => 'This name is already in use by a folder or link.']);
    }
    if (is_file($destination)) {
        $digest = hash_file('sha256', $destination);
        if ($digest === false) {
            uploadResponse(500, ['message' => 'Could not check the existing file.']);
        }
        $version = hash_hmac('sha256', $destination . "\n" . $digest, $token);
        if (!is_string($overwrite) || !hash_equals($version, $overwrite)) {
            uploadResponse(409, ['conflict' => $safeName, 'version' => $version]);
        }
    }
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        uploadResponse(500, ['message' => 'Could not save the file.']);
    }

    uploadResponse(200, ['name' => $safeName]);
}

// Get list of files and folders
function getFilesAndFolders($dir) {
    $items = ['folders' => [], 'files' => []];
    if (is_dir($dir)) {
        $scanItems = scandir($dir);
        foreach ($scanItems as $item) {
            if ($item !== '.' && $item !== '..') {
                $fullPath = $dir . $item;
                if (is_dir($fullPath)) {
                    $items['folders'][] = [
                        'name' => $item,
                        'modified' => filemtime($fullPath)
                    ];
                } else {
                    $items['files'][] = [
                        'name' => $item,
                        'size' => filesize($fullPath),
                        'modified' => filemtime($fullPath),
                        'extension' => strtolower(pathinfo($item, PATHINFO_EXTENSION))
                    ];
                }
            }
        }
    }
    
    // Sort folders and files by name
    usort($items['folders'], function($a, $b) {
        return strcmp($a['name'], $b['name']);
    });
    usort($items['files'], function($a, $b) {
        return $b['modified'] - $a['modified'];
    });
    
    return $items;
}

function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' bytes';
    }
}

function getFileIcon($extension) {
    $icons = [
        'html' => '🌐',
        'svg' => '🎨',
        'jpg' => '🖼️', 'jpeg' => '🖼️', 'png' => '🖼️', 'gif' => '🖼️', 'webp' => '🖼️',
        'md' => '📝', 'mmd' => '📊', 'mermaid' => '📊',
        'txt' => '📄',
        'env' => '⚙️',
        'json' => '🔧', 'xml' => '🧩'
    ];
    return $icons[$extension] ?? '📁';
}

function getBreadcrumbs($currentPath) {
    $breadcrumbs = [];
    if (!empty($currentPath)) {
        $parts = explode('/', $currentPath);
        $path = '';
        foreach ($parts as $part) {
            $path .= $part;
            $breadcrumbs[] = ['name' => $part, 'path' => $path];
            $path .= '/';
        }
    }
    return $breadcrumbs;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="theme-color" content="#1a1a2e">
    <title>UpBox - File Upload Tool</title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="icon" type="image/svg+xml" href="favicon-simple.svg" sizes="16x16">
    <link rel="shortcut icon" href="favicon-simple.svg">
    <link rel="apple-touch-icon" href="favicon.svg">
    
    <!-- Web App Manifest -->
    <link rel="manifest" href="manifest.json">
    
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container">
        <?php if (!isset($_SESSION['logged_in'])): ?>
            <!-- Login Form -->
            <div class="login-container">
                <div class="login-box">
                    <h1>🔐 File Upload Tool</h1>
                    <p>Please enter the password to access the upload tool</p>
                    
                    <?php if (isset($error)): ?>
                        <div class="error"><?php echo htmlspecialchars($error); ?></div>
                    <?php endif; ?>
                    
                    <form method="post" class="login-form">
                        <input type="password" name="password" placeholder="Enter password" required autofocus>
                        <button type="submit" name="login">Login</button>
                    </form>
                </div>
            </div>
        <?php else: ?>
            <!-- Main Application -->
            <header>
                <h1>📁 File Upload Tool</h1>
                <div class="header-actions">
                    <a href="?files=1" class="logout-btn">File Manager</a>
                    <a href="?settings=1" class="logout-btn">⚙️ Settings</a>
                    <a href="?logout" class="logout-btn">Logout</a>
                </div>
            </header>
            
            <!-- Messages -->
            <?php if (isset($_SESSION['message'])): ?>
                <div class="<?php echo $_SESSION['message']['type']; ?>"><?php echo htmlspecialchars($_SESSION['message']['text']); ?></div>
                <?php unset($_SESSION['message']); ?>
            <?php endif; ?>
            
            <?php if (isset($_GET['settings'])): ?>
            <!-- Settings Section -->
            <div class="password-change-section">
                <h2>⚙️ Settings</h2>
                
                <h3>Change Password</h3>
                <form method="post" class="password-form">
                    <div class="form-group">
                        <label for="current_password">Current Password:</label>
                        <input type="password" name="current_password" id="current_password" required>
                    </div>
                    <div class="form-group">
                        <label for="new_password">New Password:</label>
                        <input type="password" name="new_password" id="new_password" required minlength="6">
                    </div>
                    <div class="form-group">
                        <label for="confirm_password">Confirm New Password:</label>
                        <input type="password" name="confirm_password" id="confirm_password" required minlength="6">
                    </div>
                    <div class="form-actions">
                        <button type="submit" name="change_password" class="change-password-btn">Change Password</button>
                        <a href="index.php" class="cancel-btn">Back to Files</a>
                    </div>
                </form>
            </div>
            <?php endif; ?>
            
            <?php if (isset($_GET['files']) && !isset($_GET['settings'])): ?>
                <section id="fileManager" class="file-manager" data-token="<?php echo htmlspecialchars($_SESSION['upload_token']); ?>">
                    <header class="file-manager-header">
                        <h2>File Manager</h2>
                        <a href="index.php">Back to uploads</a>
                    </header>
                    <p id="fileManagerStatus" role="status"></p>
                    <div class="file-manager-layout">
                        <aside aria-label="File explorer">
                            <strong>content/</strong>
                            <ul id="fileTree" aria-label="Files and folders"></ul>
                        </aside>
                        <div class="file-workspace">
                            <div class="file-toolbar">
                                <span id="activeFile">Select a file to open it.</span>
                                <button type="button" id="renameFile" disabled>Rename</button>
                                <button type="button" id="saveFile" disabled>Save</button>
                            </div>
                            <div id="codeEditor" hidden></div>
                            <textarea id="plainEditor" aria-label="File contents" spellcheck="false" hidden></textarea>
                        </div>
                    </div>
                </section>
            <?php elseif (!isset($_GET['settings'])): ?>
            <!-- Upload Section -->
            <div class="upload-section">
                <h2>Upload Files</h2>
                <p class="upload-info">
                    Allowed types: <?php echo htmlspecialchars($acceptedFileTypes); ?><br>
                    Maximum size: 10MB per file
                </p>
                
                <!-- Breadcrumbs -->
                <?php if (!empty($currentPath)): ?>
                    <div class="breadcrumbs">
                        <a href="index.php">📁 Home</a>
                        <?php foreach (getBreadcrumbs($currentPath) as $crumb): ?>
                            <span class="separator"> / </span>
                            <a href="?path=<?php echo urlencode($crumb['path']); ?>"><?php echo htmlspecialchars($crumb['name']); ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                
                <!-- Create Folder Section -->
                <div class="folder-section">
                    <h3>Create New Folder</h3>
                    <form method="post" class="folder-form">
                        <input type="text" name="foldername" placeholder="Enter folder name" required>
                        <button type="submit" name="create_folder" class="folder-btn">Create Folder</button>
                    </form>
                </div>
                
                <form method="post" enctype="multipart/form-data" class="upload-form" id="uploadForm">
                    <div class="file-input-wrapper">
                        <input type="file" name="file" id="fileInput" multiple accept="<?php echo htmlspecialchars($acceptedFileTypes); ?>" required>
                        <label for="fileInput" class="file-input-label">
                            <span class="file-input-text">Choose Files</span>
                            <span class="file-input-button">Browse</span>
                        </label>
                    </div>
                    <?php if (!empty($currentPath)): ?>
                        <input type="hidden" name="path" value="<?php echo htmlspecialchars($currentPath); ?>">
                    <?php endif; ?>
                    <input type="hidden" name="upload_token" value="<?php echo htmlspecialchars($_SESSION['upload_token']); ?>">
                    <button type="submit" name="upload" class="upload-btn">Upload Files</button>
                </form>
            </div>
            
            <!-- Files and Folders List -->
            <div class="files-section">
                <h2><?php echo $currentPath ? 'Contents of /' . htmlspecialchars($currentPath) : 'Files and Folders'; ?></h2>
                <?php 
                $items = getFilesAndFolders($currentFullPath);
                $hasContent = !empty($items['folders']) || !empty($items['files']);
                
                if (!$hasContent): 
                ?>
                    <p class="no-files">No files or folders yet.</p>
                <?php else: ?>
                    <div class="files-grid">
                        <!-- Back button if in subfolder -->
                        <?php if (!empty($currentPath)): ?>
                            <?php 
                            $parentPath = dirname($currentPath);
                            if ($parentPath === '.') $parentPath = '';
                            ?>
                            <div class="file-item folder-item">
                                <div class="file-icon">⬆️</div>
                                <div class="file-info">
                                    <a href="<?php echo $parentPath ? '?path=' . urlencode($parentPath) : 'index.php'; ?>" class="file-name">
                                        .. (Back)
                                    </a>
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Folders -->
                        <?php foreach ($items['folders'] as $folder): ?>
                            <div class="file-item folder-item">
                                <div class="file-icon">📁</div>
                                <div class="file-info">
                                    <a href="?path=<?php echo urlencode($currentPath ? $currentPath . '/' . $folder['name'] : $folder['name']); ?>" class="file-name">
                                        <?php echo htmlspecialchars($folder['name']); ?>
                                    </a>
                                    <div class="file-meta">
                                        <span class="file-date"><?php echo date('M j, Y H:i', $folder['modified']); ?></span>
                                    </div>
                                </div>
                                <div class="file-actions">
                                    <form method="post" class="delete-form" style="display: inline;" onsubmit="return confirmDelete('<?php echo htmlspecialchars($folder['name'], ENT_QUOTES); ?>')">
                                        <input type="hidden" name="filename" value="<?php echo htmlspecialchars($folder['name']); ?>">
                                        <input type="hidden" name="is_folder" value="1">
                                        <button type="submit" name="delete" class="delete-btn" title="Delete folder">🗑️</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        
                        <!-- Files -->
                        <?php foreach ($items['files'] as $file): ?>
                            <div class="file-item">
                                <div class="file-icon"><?php echo getFileIcon($file['extension']); ?></div>
                                <div class="file-info">
                                    <a href="<?php echo 'content/' . ($currentPath ? $currentPath . '/' : '') . htmlspecialchars($file['name']); ?>" 
                                       target="_blank" class="file-name">
                                        <?php echo htmlspecialchars($file['name']); ?>
                                    </a>
                                    <div class="file-meta">
                                        <span class="file-size"><?php echo formatFileSize($file['size']); ?></span>
                                        <span class="file-date"><?php echo date('M j, Y H:i', $file['modified']); ?></span>
                                    </div>
                                </div>
                                <div class="file-actions">
                                    <a href="<?php echo 'content/' . ($currentPath ? $currentPath . '/' : '') . htmlspecialchars($file['name']); ?>" 
                                       download="<?php echo htmlspecialchars($file['name']); ?>" 
                                       class="download-btn" 
                                       title="Download file">📥</a>
                                    <form method="post" class="delete-form" style="display: inline;" onsubmit="return confirmDelete('<?php echo htmlspecialchars($file['name'], ENT_QUOTES); ?>')">
                                        <input type="hidden" name="filename" value="<?php echo htmlspecialchars($file['name']); ?>">
                                        <button type="submit" name="delete" class="delete-btn" title="Delete file">🗑️</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    
    <script src="app.js"></script>
    <?php if (isset($_SESSION['logged_in'], $_GET['files']) && !isset($_GET['settings'])): ?>
        <script src="file-manager.js" defer></script>
    <?php endif; ?>
</body>
</html>
