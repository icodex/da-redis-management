<?php

namespace DirectAdmin\RedisManagement\Controllers;

class RedisController
{
    private $_config = array();
    private $_instances = array();
    private $_basePath;
    private $_nextInstancePort;

    public function __construct()
    {
        $this->init();
    }

    public function init()
    {
        $this->_basePath = dirname(dirname(__DIR__));
        $this->_config = require $this->_basePath . '/php/Config/main.php';

        $localConfigPath = $this->_basePath . '/php/Config/local.php';
        if (is_file($localConfigPath)) {
            $localConfig = require $localConfigPath;
            if (is_array($localConfig)) {
                $this->_config = array_replace_recursive($this->_config, $localConfig);
            }
        }

        $this->_nextInstancePort = (int) $this->_config['plugin']['startPort'];
        $dataPath = $this->_getDataPath();
        if (is_file($dataPath)) {
            $jsonContent = file_get_contents($dataPath);
            if ($jsonContent === false) {
                throw new \RuntimeException('Redis instance data file is not readable by the plugin runtime user.');
            }
            $json = json_decode($jsonContent, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException('Redis instance data file contains invalid JSON.');
            }
            if (is_array($json)) {
                $this->_instances = isset($json['instances']) && is_array($json['instances']) ? $json['instances'] : array();
                if (isset($json['nextInstancePort']) && is_numeric($json['nextInstancePort'])) {
                    $this->_nextInstancePort = (int) $json['nextInstancePort'];
                }
            }
        }
    }

    public function getInstances($username = null)
    {
        if ($username !== null && $username !== '') {
            return isset($this->_instances[$username]) ? $this->_instances[$username] : null;
        }

        return $this->_instances ? $this->_instances : null;
    }

    public function createInstance($username)
    {
        if (!$this->_isValidUsername($username)) {
            return false;
        }

        $port = $this->_findAvailablePort();
        if ($port === null) {
            return false;
        }

        $password = $this->_generatePassword();
        $instancePath = $this->_getInstanceDataPath($port);

        if (!$this->_createInstanceConfig($port, $password)) {
            return false;
        }
        if (!$this->_ensureDirectory($instancePath, 0750, $this->_config['redis']['user'], $this->_config['redis']['group'])) {
            $this->_deleteInstanceConfig($port);
            return false;
        }

        if (!$this->_enableService($port) || !$this->_startService($port)) {
            $this->_disableService($port);
            $this->_stopService($port);
            $this->_deleteInstanceConfig($port);
            $this->_removeDirectory($instancePath);
            return false;
        }

        if (!isset($this->_instances[$username])) {
            $this->_instances[$username] = array();
        }
        $this->_instances[$username][$port] = array(
            'username' => $username,
            'port' => $port,
            'password' => $password,
            'created' => time(),
        );
        $this->_nextInstancePort = $port + 1;

        if (!$this->_saveData()) {
            unset($this->_instances[$username][$port]);
            if (!$this->_instances[$username]) {
                unset($this->_instances[$username]);
            }
            $this->_disableService($port);
            $this->_stopService($port);
            $this->_deleteInstanceConfig($port);
            $this->_removeDirectory($instancePath);
            return false;
        }

        return true;
    }

    public function deleteInstance($username, $port)
    {
        $port = (string) $port;
        if (!$this->_isValidUsername($username) || !$this->_isValidPort($port)
            || !isset($this->_instances[$username][$port])) {
            return false;
        }

        if (!$this->_stopService($port) || !$this->_disableService($port)) {
            return false;
        }

        if (!$this->_deleteInstanceConfig($port)) {
            return false;
        }
        if (!$this->_removeDirectory($this->_getInstanceDataPath($port))) {
            return false;
        }

        unset($this->_instances[$username][$port]);
        if (!$this->_instances[$username]) {
            unset($this->_instances[$username]);
        }

        return $this->_saveData();
    }

    public function deleteAllUserInstances($username)
    {
        if (!$this->_isValidUsername($username)) {
            return false;
        }
        if (empty($this->_instances[$username])) {
            return true;
        }

        $success = true;
        foreach (array_keys($this->_instances[$username]) as $port) {
            if (!$this->deleteInstance($username, $port)) {
                $success = false;
            }
        }

        return $success;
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
        return is_string($port) && ctype_digit($port) && (int) $port >= 1024 && (int) $port <= 65535;
    }

    private function _findAvailablePort()
    {
        $port = max(1024, (int) $this->_nextInstancePort);
        while ($port <= 65535) {
            $used = false;
            foreach ($this->_instances as $userInstances) {
                if (isset($userInstances[$port])) {
                    $used = true;
                    break;
                }
            }
            if (!$used && !file_exists($this->_config['redis']['configDir'] . '/' . $port . '.conf')
                && !is_dir($this->_getInstanceDataPath($port))) {
                return $port;
            }
            $port++;
        }

        return null;
    }

    private function _saveData()
    {
        $path = $this->_getDataPath();
        $directory = dirname($path);
        if (!$this->_ensureDirectory($directory, 0750, $this->_config['plugin']['dataUser'], $this->_config['plugin']['dataGroup'])) {
            return false;
        }

        $json = json_encode(array(
            'instances' => $this->_instances,
            'nextInstancePort' => $this->_nextInstancePort,
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        $temporaryPath = tempnam($directory, '.instances-');
        if ($temporaryPath === false) {
            return false;
        }
        $written = file_put_contents($temporaryPath, $json . PHP_EOL, LOCK_EX);
        if ($written === false || !chmod($temporaryPath, 0600) || !rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            return false;
        }

        return true;
    }

    private function _createInstanceConfig($port, $password)
    {
        $templatePath = $this->_basePath . '/php/Templates/redis-instance.conf';
        $template = file_get_contents($templatePath);
        if ($template === false) {
            return false;
        }

        $config = str_replace(
            array('{{ port }}', '{{ password }}', '{{ dataDir }}'),
            array((string) $port, $password, $this->_getInstanceDataPath($port)),
            $template
        );
        $directory = $this->_config['redis']['configDir'];
        if (!$this->_ensureDirectory($directory, 0750, $this->_config['redis']['user'], $this->_config['redis']['group'])) {
            return false;
        }

        $path = $directory . '/' . $port . '.conf';
        if (file_put_contents($path, $config, LOCK_EX) === false) {
            return false;
        }
        @chown($path, $this->_config['redis']['user']);
        @chgrp($path, $this->_config['redis']['group']);

        return chmod($path, 0640);
    }

    public function _deleteInstanceConfig($port)
    {
        $port = (string) $port;
        if (!$this->_isValidPort($port)) {
            return false;
        }
        $path = $this->_config['redis']['configDir'] . '/' . $port . '.conf';

        return !file_exists($path) || unlink($path);
    }

    private function _ensureDirectory($path, $mode, $user = null, $group = null)
    {
        if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path)) {
            return false;
        }
        if ($user !== null) {
            @chown($path, $user);
        }
        if ($group !== null) {
            @chgrp($path, $group);
        }
        @chmod($path, $mode);

        return true;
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
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (!$this->_removeDirectory($path . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }

        return rmdir($path);
    }

    public function _enableService($port)
    {
        return $this->_runServiceCommand('enable', $port);
    }

    public function _disableService($port)
    {
        return $this->_runServiceCommand('disable', $port);
    }

    public function _startService($port)
    {
        return $this->_runServiceCommand('start', $port);
    }

    public function _stopService($port)
    {
        return $this->_runServiceCommand('stop', $port);
    }

    private function _runServiceCommand($action, $port)
    {
        if (!$this->_isValidPort((string) $port)) {
            return false;
        }
        $allowedActions = array('enable', 'disable', 'start', 'stop');
        if (!in_array($action, $allowedActions, true)) {
            return false;
        }

        return $this->_exec(array(
            'sudo', '-n', '/usr/local/sbin/redis-management-helper', $action, (string) (int) $port,
        ));
    }

    public function _exec($command)
    {
        if (!is_array($command) || !$command) {
            return false;
        }

        $descriptors = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }

    private function _generatePassword($length = 32)
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$%&*?';
        $password = '';
        $maxIndex = strlen($alphabet) - 1;
        for ($index = 0; $index < $length; $index++) {
            $password .= $alphabet[random_int(0, $maxIndex)];
        }

        return $password;
    }
}
