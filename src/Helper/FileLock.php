<?php
/**
 * 2026 Dialog
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 * @author    Axel Paillaud <contact@axelweb.fr>
 * @copyright 2026 Dialog
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Dialog\AskDialog\Helper;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A lock one process at a time holds on a file. The system releases it when the process ends,
 * however it ends, so a killed export never leaves a stale lock.
 */
class FileLock
{
    /** @var resource */
    private $handle;

    /** @param resource $handle */
    private function __construct($handle)
    {
        $this->handle = $handle;
    }

    /**
     * @param bool $isPatient whether to wait for the process that holds the lock
     *
     * @return self|null null when another process holds the lock, never when patient
     *
     * @throws \RuntimeException when the file cannot be locked at all
     */
    public static function acquire(string $path, bool $isPatient = false): ?self
    {
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the lock ' . $path);
        }

        $isHeld = 0;
        if (flock($handle, $isPatient ? LOCK_EX : LOCK_EX | LOCK_NB, $isHeld)) {
            return new self($handle);
        }
        fclose($handle);
        if (!$isHeld) {
            throw new \RuntimeException('This server cannot lock ' . $path);
        }

        return null;
    }

    public function release(): void
    {
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}
