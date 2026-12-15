<?php

namespace DirectAdmin\RedisManagement\Controllers;

class RedisController
{
    private $_config;
    private $_instances;
    private $_basePath;

    public function __construct()
    {
        $this->init();
    }

    public function init()
    {
        $this->_basePath = dirname(__DIR__, 2);
        $this->_config = require $this->_basePath . '/php/Config/main.php';
        $local = $this->_basePath . '/php/Config/local.php';
        if (is_file($local)) {
            $overrides = require $local;
            if (is_array($overrides)) {
                $this->_config = array_replace_recursive($this->_config, $overrides);
            }
        }
        $this->_loadData();
    }

    private function _loadData()
    {
        $this->_instances = array();
        $path = $this->_getDataPath();
        clearstatcache();
        if (!file_exists($path)) {
            return;
        }
        $content = file_get_contents($path);
        $data = $content === false ? null : json_decode($content, true);
        if (!isset($data['instances']) || !is_array($data['instances'])) {
            throw new \RuntimeException('Cannot read the Redis instance index; refusing to overwrite it.');
        }
        $this->_instances = $data['instances'];
    }

    private function _nextPortCandidate()
    {
        $first = max(1024, (int) $this->_config['plugin']['startPort']);
        $next = $first;
        foreach ($this->_instances as $entries) {
            foreach ($entries as $port => $_) {
                if ($this->_isValidPort((string) $port)) {
                    $next = max($next, (int) $port + 1);
                }
            }
        }
        return $next <= 65535 ? $next : $first;
    }

    public function getInstances($username)
    {
        return $this->_isValidUsername($username) ? ($this->_instances[$username] ?? null) : null;
    }

    public function getAllInstances()
    {
        return $this->_instances;
    }

    private function _getDataPath()
    {
        return $this->_basePath . '/' . ltrim($this->_config['plugin']['dataFile'], '/');
    }

    private function _getInstanceDataPath($port)
    {
        return rtrim($this->_config['redis']['dataDir'], '/') . '/' . $port;
    }

    private function _isValidUsername($username)
    {
        return is_string($username) && preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,31}$/D', $username) === 1;
    }

    private function _isValidPort($port)
    {
        return is_string($port) && ctype_digit($port) && (string) (int) $port === $port
            && (int) $port >= 1024 && (int) $port <= 65535;
    }

    private function _dataDirectory()
    {
        $dir = dirname($this->_getDataPath());
        $cfg = $this->_config['plugin'];
        if (!$this->_ensureDirectory($dir, 0750, $cfg['dataUser'], $cfg['dataGroup'])) {
            throw new \RuntimeException('Cannot secure the Redis index directory.');
        }
        return $dir;
    }

    private function _withIndexLock($operation)
    {
        $lock = fopen($this->_dataDirectory() . '/.instances.lock', 'c');
        if (!$lock) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return false;
            }
            $this->_loadData();
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function _formKey()
    {
        $path = $this->_dataDirectory() . '/.form-key';
        if (!is_file($path)) {
            // Publish without replacing a key concurrently created by another request.
            if (!$this->_writePrivateFile($path, random_bytes(32), 0600, false) && !is_file($path)) {
                throw new \RuntimeException('Cannot create the form signing key.');
            }
        }
        $key = file_get_contents($path);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Invalid form signing key.');
        }
        return $key;
    }

    private function _signAction($username, $action, $port, $expiry)
    {
        if (!$this->_isValidUsername($username) || !(($action === 'create' && $port === '')
            || ($action === 'delete' && $this->_isValidPort($port)))) {
            return null;
        }
        return $expiry . '.' . hash_hmac('sha256', implode(':', array($username, $action, $port, $expiry)), $this->_formKey());
    }

    public function getActionToken($username, $action, $port = '')
    {
        return $this->_signAction($username, $action, $port, time() + 900);
    }

    public function isValidActionToken($username, $action, $port, $token)
    {
        if (!is_string($token) || !preg_match('/^([0-9]{10})\.[0-9a-f]{64}$/D', $token, $m)
            || (int) $m[1] <= time() || (int) $m[1] > time() + 900) {
            return false;
        }
        $expected = $this->_signAction($username, $action, $port, $m[1]);
        return $expected !== null && hash_equals($expected, $token);
    }

    public function createInstance($username)
    {
        return $this->_isValidUsername($username) && $this->_withIndexLock(function () use ($username) {
            $port = $this->_findAvailablePort();
            if ($port === null) {
                error_log('No available Redis instance port.');
                return false;
            }
            $password = $this->_generatePassword();
            $instancePath = $this->_getInstanceDataPath($port);
            if (!$this->_createInstanceConfig($port, $password)) {
                return false;
            }
            $cfg = $this->_config['redis'];
            if (!$this->_ensureDirectory($instancePath, 0750, $cfg['user'], $cfg['group'])) {
                $this->_deleteInstanceConfig($port);
                return false;
            }
            if ($this->_enableService($port) && $this->_startService($port)) {
                $this->_instances[$username][$port] = array(
                    'username' => $username, 'port' => $port, 'password' => $password, 'created' => time(),
                );
                if ($this->_saveData()) {
                    return true;
                }
            }
            // Do not remove a potentially live service's data if rollback fails.
            $stopped = $this->_stopService($port);
            $disabled = $this->_disableService($port);
            if (!$stopped || !$disabled || !$this->_deleteInstanceConfig($port) || !$this->_removeDirectory($instancePath)) {
                error_log("Incomplete Redis creation rollback for port $port; inspect service, config and data.");
            }
            $this->_loadData();
            return false;
        });
    }

    public function deleteInstance($username, $port)
    {
        $port = is_int($port) ? (string) $port : $port;
        return $this->_isValidUsername($username) && $this->_isValidPort($port)
            && $this->_withIndexLock(function () use ($username, $port) {
                return $this->_deleteLocked($username, $port);
            });
    }

    private function _deleteLocked($username, $port)
    {
        if (!isset($this->_instances[$username][$port])) {
            return false;
        }
        if (!$this->_stopService($port) || !$this->_disableService($port)
            || !$this->_deleteInstanceConfig($port) || !$this->_removeDirectory($this->_getInstanceDataPath($port))) {
            error_log("Redis deletion incomplete for port $port; index entry retained for retry.");
            return false;
        }
        unset($this->_instances[$username][$port]);
        if (!$this->_instances[$username]) {
            unset($this->_instances[$username]);
        }
        if (!$this->_saveData()) {
            error_log("Redis port $port removed but index commit failed; retry cleanup.");
            $this->_loadData();
            return false;
        }
        return true;
    }

    public function deleteAllUserInstances($username)
    {
        return $this->_isValidUsername($username) && $this->_withIndexLock(function () use ($username) {
            $success = true;
            foreach (array_keys($this->_instances[$username] ?? array()) as $port) {
                if (!$this->_isValidPort((string) $port) || !$this->_deleteLocked($username, $port)) {
                    $success = false;
                }
            }
            return $success;
        });
    }

    private function _findAvailablePort()
    {
        $first = max(1024, (int) $this->_config['plugin']['startPort']);
        if ($first > 65535) {
            return null;
        }
        $port = $this->_nextPortCandidate();
        for ($i = $first; $i <= 65535; $i++, $port++) {
            if ($port > 65535) {
                $port = $first;
            }
            foreach ($this->_instances as $entries) {
                if (isset($entries[$port])) {
                    continue 2;
                }
            }
            if (file_exists($this->_config['redis']['configDir'] . '/' . $port . '.conf') || file_exists($this->_getInstanceDataPath($port))) {
                continue;
            }
            $probe = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $reason, STREAM_SERVER_BIND);
            if ($probe !== false) {
                fclose($probe);
                return $port;
            }
            // The port check is advisory. systemd's READY notification is authoritative.
        }
        return null;
    }

    private function _saveData()
    {
        $json = json_encode(array('instances' => $this->_instances, 'nextInstancePort' => $this->_nextPortCandidate()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return $json !== false && $this->_writePrivateFile($this->_getDataPath(), $json . PHP_EOL, 0600, true);
    }

    private function _writePrivateFile($path, $content, $mode, $replace)
    {
        $dir = dirname($path);
        $tmp = tempnam($dir, '.redis-');
        if ($tmp === false) {
            return false;
        }
        try {
            if (realpath(dirname($tmp)) !== realpath($dir) || file_put_contents($tmp, $content) !== strlen($content) || !chmod($tmp, $mode)) {
                return false;
            }
            return $replace ? rename($tmp, $path) : @link($tmp, $path);
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function _createInstanceConfig($port, $password)
    {
        $template = file_get_contents($this->_basePath . '/php/Templates/redis-instance.conf');
        $cfg = $this->_config['redis'];
        if ($template === false || !$this->_ensureDirectory($cfg['configDir'], 0750, $cfg['user'], $cfg['group'])) {
            return false;
        }
        $content = strtr($template, array('{{ port }}' => $port, '{{ password }}' => $password, '{{ dataDir }}' => $this->_getInstanceDataPath($port)));
        return $this->_writePrivateFile($cfg['configDir'] . '/' . $port . '.conf', $content, 0640, false);
    }

    private function _deleteInstanceConfig($port)
    {
        $path = $this->_config['redis']['configDir'] . '/' . $port . '.conf';
        return !file_exists($path) || unlink($path);
    }

    private function _ensureDirectory($path, $mode, $user, $group)
    {
        if (is_link($path) || (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path))) {
            return false;
        }
        return ($user === null || chown($path, $user)) && ($group === null || chgrp($path, $group)) && chmod($path, $mode);
    }

    private function _removeDirectory($path)
    {
        if (is_link($path) || is_file($path)) {
            return unlink($path);
        }
        if (!is_dir($path)) {
            return true;
        }
        $items = scandir($path);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item !== '.' && $item !== '..' && !$this->_removeDirectory($path . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }
        return rmdir($path);
    }

    public function _enableService($port) { return $this->_runServiceCommand('enable', $port); }
    public function _disableService($port) { return $this->_runServiceCommand('disable', $port); }
    public function _startService($port) { return $this->_runServiceCommand('start', $port); }
    public function _stopService($port) { return $this->_runServiceCommand('stop', $port); }

    private function _runServiceCommand($action, $port)
    {
        if (!$this->_isValidPort((string) $port) || !in_array($action, array('enable', 'disable', 'start', 'stop'), true)) {
            return false;
        }
        $descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1));
        $process = proc_open(array('/usr/bin/timeout', '-k', '5', '65', '/usr/bin/sudo', '-n', '/usr/local/sbin/redis-management-helper', $action, (string) $port), $descriptors, $pipes);
        if (!is_resource($process)) {
            error_log("Cannot launch Redis service helper: $action $port");
            return false;
        }
        $output = stream_get_contents($pipes[1], 2048);
        while (!feof($pipes[1]) && fread($pipes[1], 8192) !== false) {}
        fclose($pipes[1]);
        $status = proc_close($process);
        if ($status !== 0) {
            error_log("Redis service $action $port failed ($status): " . trim((string) $output));
        }
        return $status === 0;
    }

    private function _generatePassword()
    {
        return bin2hex(random_bytes(24));
    }
}
