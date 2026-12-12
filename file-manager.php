<?php

function resolveManagedPath($root, $path) {
    if (!is_string($path) || strpos($path, "\0") !== false || strpos($path, '\\') !== false ||
        strpos($path, ':') !== false) {
        uploadResponse(400, ['message' => 'Invalid file path.']);
    }

    $target = $root;
    if ($path !== '') {
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                uploadResponse(400, ['message' => 'Invalid file path.']);
            }
            $target .= DIRECTORY_SEPARATOR . $part;
            if (is_link($target)) {
                uploadResponse(404, ['message' => 'File or folder not found.']);
            }
        }
    }

    $resolved = realpath($target);
    if ($resolved === false || ($resolved !== $root && strpos($resolved, $root . DIRECTORY_SEPARATOR) !== 0)) {
        uploadResponse(404, ['message' => 'File or folder not found.']);
    }
    return $resolved;
}

function readManagedText($target, $limit) {
    $text = @file_get_contents($target, false, null, 0, $limit + 1);
    if ($text === false || strlen($text) > $limit || strpos($text, "\0") !== false || preg_match('//u', $text) !== 1) {
        return null;
    }
    return $text;
}

function handleFileManager($root, $allowedExtensions, $lockPath) {
    header('Cache-Control: no-store');
    if (!isset($_SESSION['logged_in'])) {
        uploadResponse(401, ['message' => 'Sign in to use the file manager.']);
    }

    $action = $_GET['file_api'];
    $write = in_array($action, ['save', 'rename'], true);
    if ($_SERVER['REQUEST_METHOD'] !== ($write ? 'POST' : 'GET')) {
        uploadResponse(405, ['message' => 'Method not allowed.']);
    }

    if ($write) {
        $token = $_SERVER['HTTP_X_FILE_TOKEN'] ?? '';
        if (!hash_equals($_SESSION['upload_token'], $token)) {
            uploadResponse(403, ['message' => 'Refresh the page and try again.']);
        }
        $lock = @fopen($lockPath, 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            uploadResponse(500, ['message' => 'Could not lock the files. Try again.']);
        }
    }

    $path = $_GET['file'] ?? '';
    $target = resolveManagedPath($root, $path);
    if ($action === 'list') {
        $entries = is_dir($target) ? @scandir($target) : false;
        if ($entries === false) {
            uploadResponse(404, ['message' => 'Could not list the folder.']);
        }
        $folders = [];
        $files = [];
        foreach ($entries as $name) {
            $entry = $target . DIRECTORY_SEPARATOR . $name;
            if ($name === '.' || $name === '..' || is_link($entry)) {
                continue;
            }
            if (is_dir($entry)) {
                $folders[] = ['name' => $name, 'folder' => true];
            } elseif (is_file($entry)) {
                $files[] = ['name' => $name, 'folder' => false];
            }
        }
        uploadResponse(200, ['entries' => array_merge($folders, $files)]);
    }
    if (!is_file($target)) {
        uploadResponse(404, ['message' => 'File not found.']);
    }

    if ($action === 'rename') {
        $name = $_POST['name'] ?? '';
        $extension = is_string($name) ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';
        if (!in_array($extension, $allowedExtensions, true) ||
            !preg_match('/\A(?:[a-zA-Z0-9_][a-zA-Z0-9._ -]*|\.env)\z/', $name) ||
            preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\s*\./i', $name)) {
            uploadResponse(400, ['message' => 'Choose a valid file name with a supported extension.']);
        }
        $destination = dirname($target) . DIRECTORY_SEPARATOR . $name;
        if ($destination !== $target) {
            if (file_exists($destination) || is_link($destination)) {
                uploadResponse(409, ['message' => 'That name is already in use.']);
            }
            if (!@rename($target, $destination)) {
                uploadResponse(500, ['message' => 'Could not rename the file.']);
            }
        }
        $separator = strrpos($path, '/');
        uploadResponse(200, ['path' => ($separator === false ? '' : substr($path, 0, $separator + 1)) . $name]);
    }

    $extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
    $textExtensions = ['html', 'htm', 'css', 'js', 'mjs', 'json', 'webmanifest', 'xml', 'map', 'svg', 'md', 'mmd', 'mermaid', 'txt', 'env'];
    $limit = 1024 * 1024;
    $text = in_array($extension, $textExtensions, true) ? readManagedText($target, $limit) : null;
    if ($action === 'read') {
        uploadResponse(200, $text === null ? ['editable' => false] : [
            'editable' => true,
            'text' => $text,
            'version' => hash('sha256', $text)
        ]);
    }
    if ($action !== 'save' || $text === null) {
        uploadResponse(400, ['message' => 'This file cannot be edited.']);
    }

    $version = $_POST['version'] ?? '';
    if (!is_string($version) || !hash_equals(hash('sha256', $text), $version)) {
        uploadResponse(409, ['message' => 'The file changed on the server. Copy your edits before reopening it.']);
    }
    $updated = $_POST['text'] ?? null;
    if (!is_string($updated) || strlen($updated) > $limit || strpos($updated, "\0") !== false || preg_match('//u', $updated) !== 1) {
        uploadResponse(400, ['message' => 'Use UTF-8 text up to 1 MB.']);
    }
    $temporary = dirname($target) . DIRECTORY_SEPARATOR . '.upbox-' . bin2hex(random_bytes(16)) . '.tmp';
    if (@file_put_contents($temporary, $updated) !== strlen($updated) ||
        !@chmod($temporary, fileperms($target) & 0777) || !@rename($temporary, $target)) {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
        uploadResponse(500, ['message' => 'Could not save the file.']);
    }
    uploadResponse(200, ['version' => hash('sha256', $updated)]);
}
