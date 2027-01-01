<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\DTO\Install;

class Prerequisites
{
    public array $errors = [];

    private string $phpVersion;

    private array $requiredExtensions = [
        'openssl',
        'pdo',
        'mbstring',
        'tokenizer',
        'xml',
        'ctype',
        'json',
        'bcmath',
        'curl',
        'fileinfo',
        'gd',
        'zip',
        'intl',
        'dom',
        'libxml',
        'simplexml',
    ];

    public const REQUIRED_PHP_VERSION = '8.3.0';

    public function __construct()
    {
        $this->phpVersion = phpversion();

        $this->checkExtensions();
        $this->checkPhpVersion();
    }

    private function checkPhpVersion(): void
    {
        if (version_compare($this->phpVersion, self::REQUIRED_PHP_VERSION, '<')) {
            $this->errors[] = "The PHP version {$this->phpVersion} is not supported. Please use PHP version ".self::REQUIRED_PHP_VERSION.' or higher.';
        }
    }

    private function checkExtensions(): void
    {
        foreach ($this->requiredExtensions as $extension) {
            if (! extension_loaded($extension)) {
                $this->errors[] = "The extension {$extension} is not loaded";
            }
        }
    }
}
