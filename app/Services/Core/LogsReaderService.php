<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Services\Core;

use App\Core\Logs\Level;
use App\Core\Logs\Pattern;

/**
 * @see https://github.com/rap2hpoutre/laravel-log-viewer/blob/master/src/Rap2hpoutre/LaravelLogViewer/LaravelLogViewer.php
 */
class LogsReaderService
{
    const MAX_FILE_SIZE = 52428800;

    private string $file = '';

    private string $folder = '';

    private string $storage_path;

    private Level $level;

    private Pattern $pattern;

    /**
     * LaravelLogViewer constructor.
     */
    public function __construct()
    {
        $this->level = new Level;
        $this->pattern = new Pattern;
        $this->storage_path = storage_path('logs');

    }

    public function setFolder(string $folder): void
    {
        $path = app('files')->exists($folder) ? $folder : $this->storage_path.'/'.$folder;
        if (! $this->isInside($path, $this->storage_path) || $this->isValidFolder($folder)) {
            throw new \Exception('No such log file: '.$folder);
        }
        if (app('files')->exists($folder)) {

            $this->folder = $folder;
        } elseif (is_array($this->storage_path)) {

            foreach ($this->storage_path as $value) {

                $logsPath = $value.'/'.$folder;

                if (app('files')->exists($logsPath)) {
                    $this->folder = $folder;
                    break;
                }
            }
        } else {

            $logsPath = $this->storage_path.'/'.$folder;
            if (app('files')->exists($logsPath)) {
                $this->folder = $folder;
            }

        }
    }

    /**
     * @throws \Exception
     */
    public function setFile(string $file): void
    {
        $file = $this->pathToLogFile($file);

        if (! str_contains($file, '.log') || $this->isValidFolder($file)) {
            throw new \Exception('No such log file: '.$file);
        }
        if (app('files')->exists($file)) {
            $this->file = $file;
        }
    }

    /**
     * @throws \Exception
     */
    public function pathToLogFile(string $file): string
    {
        $logsPath = $this->storage_path;
        if (! app('files')->exists($file)) { // an absolute path is kept, a name is looked up in the logs folder
            $logsPath .= ($this->folder) ? '/'.$this->folder : '';
            $file = $logsPath.'/'.$file;
        }
        // Defense-in-depth: reject symlinks anywhere in the chain and
        // require the real path to stay strictly under the logs root.
        // Without this, an admin who can plant a symlink under storage/logs
        // can read /etc/passwd or another tenant's volume on a shared FS.
        if (! $this->isInside($file, $logsPath) || is_link($file) || is_link($logsPath)) {
            throw new \Exception('No such log file: '.$file);
        }

        return $file;
    }

    private function isInside(string $path, string $root): bool
    {
        $realPath = realpath($path);
        $realRoot = realpath($root);

        return $realPath !== false && $realRoot !== false && str_starts_with($realPath, $realRoot.DIRECTORY_SEPARATOR);
    }

    public function all(): ?array
    {
        $log = [];

        if (! $this->file) {
            $log_file = (! $this->folder) ? $this->getFiles() : $this->getFolderFiles();
            if (! count($log_file)) {
                return [];
            }
            $this->file = $log_file[0];
        }

        $max_file_size = function_exists('config') ? config('logviewer.max_file_size', self::MAX_FILE_SIZE) : self::MAX_FILE_SIZE;
        if (app('files')->size($this->file) > $max_file_size) {
            return null;
        }

        if (! is_readable($this->file)) {
            return [[
                'context' => '',
                'level' => '',
                'date' => null,
                'text' => 'Log file "'.$this->file.'" not readable',
                'stack' => '',
            ]];
        }

        $file = app('files')->get($this->file);

        preg_match_all($this->pattern->getPattern('logs'), $file, $headings);

        if (! is_array($headings)) {
            return $log;
        }

        $log_data = preg_split($this->pattern->getPattern('logs'), $file);

        if ($log_data[0] < 1) {
            array_shift($log_data);
        }

        foreach ($headings as $h) {
            for ($i = 0, $j = count($h); $i < $j; $i++) {
                foreach ($this->level->all() as $level) {
                    if (strpos(strtolower($h[$i]), '.'.$level) || strpos(strtolower($h[$i]), $level.':')) {

                        preg_match($this->pattern->getPattern('current_log', 0).$level.$this->pattern->getPattern('current_log', 1), $h[$i], $current);
                        if (! isset($current[4])) {
                            continue;
                        }

                        $log[] = [
                            'context' => $current[3],
                            'level' => $level,
                            'folder' => $this->folder,
                            'level_class' => $this->level->cssClass($level),
                            'level_img' => $this->level->img($level),
                            'date' => $current[1],
                            'text' => $current[4],
                            'in_file' => isset($current[5]) ? $current[5] : null,
                            'stack' => preg_replace("/^\n*/", '', $log_data[$i]),
                        ];
                    }
                }
            }
        }

        if (empty($log)) {

            $lines = explode(PHP_EOL, $file);
            $log = [];

            foreach ($lines as $key => $line) {
                $log[] = [
                    'context' => '',
                    'level' => '',
                    'folder' => '',
                    'level_class' => '',
                    'level_img' => '',
                    'date' => $key + 1,
                    'text' => $line,
                    'in_file' => null,
                    'stack' => '',
                ];
            }
        }

        return array_reverse($log);
    }

    /**Returns an array of
     * all subdirectories of specified directory
     *
     * @param string $folder
     *
     * @return array
     */
    public function getFolders(string $folder = ''): array
    {
        $folders = [];
        $listObject = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storage_path.'/'.$folder, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($listObject as $fileinfo) {
            if ($fileinfo->isDir()) {
                $folders[] = $fileinfo->getRealPath();
            }
        }

        return $folders;
    }

    public function getFolderFiles(bool $basename = false): array
    {
        return $this->getFiles($basename, $this->folder);
    }

    public function getFiles(bool $basename = false, string $folder = ''): array
    {
        $files = [];
        $pattern = '*.log';
        $fullPath = \Str::startsWith($folder, $this->storage_path) ? $folder : $this->storage_path.'/'.$folder;

        $listObject = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fullPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($listObject as $fileinfo) {
            if (! $fileinfo->isDir() && strtolower(pathinfo($fileinfo->getRealPath(), PATHINFO_EXTENSION)) == explode('.', $pattern)[1] && $this->isInside($fileinfo->getRealPath(), $this->storage_path)) {
                $files[] = $basename ? basename($fileinfo->getRealPath()) : $fileinfo->getRealPath();
            }
        }

        arsort($files);

        return array_values($files);
    }

    /** @return array{folders: array<string, array>, files: list<array{name: string, path: string}>} */
    public function tree(): array
    {
        $tree = ['folders' => [], 'files' => []];
        $root = realpath($this->storage_path);
        foreach ($this->getFiles() as $path) {
            $folders = explode(DIRECTORY_SEPARATOR, substr($path, strlen($root) + 1));
            $name = array_pop($folders);
            $node = &$tree;
            foreach ($folders as $folder) {
                $node['folders'][$folder] ??= ['folders' => [], 'files' => []];
                $node = &$node['folders'][$folder];
            }
            $node['files'][] = ['name' => $name, 'path' => $path];
            unset($node);
        }

        return $tree;
    }

    public function getStoragePath(): string
    {
        return $this->storage_path;
    }

    public function setStoragePath(string $path): void
    {
        $this->storage_path = $path;
    }

    public function getFolderName(): string
    {
        return $this->folder;
    }

    public function getFilePath(): string
    {
        return $this->file;
    }

    public function getFileName(): string
    {
        return basename($this->file);
    }

    public function get()
    {
        try {
            if (app('files')->size($this->file) > self::MAX_FILE_SIZE) {
                $content = 'File too big ('.round(app('files')->size($this->file) / 1048576, 2).'Mo) to be displayed. This content is last logs truncated.'.PHP_EOL;
                $file = fopen($this->file, 'r');
                if ($file === false) {
                    return response()->json(['error' => 'Unable to open file.'], 500);
                }
                $numChars = 1024 * 100;
                fseek($file, -$numChars, SEEK_END);

                $content .= fread($file, $numChars);
                fclose($file);

                return $content;
            }

            return app('files')->get($this->file);
        } catch (\Illuminate\Contracts\Filesystem\FileNotFoundException $e) {
            return '';
        }
    }

    private function isValidFolder(string $folder): bool
    {
        $documentRoot = request()->server('DOCUMENT_ROOT');
        $documentRoot = str_replace('/public', '', $documentRoot);

        return str_contains($documentRoot, $folder);
    }
}
