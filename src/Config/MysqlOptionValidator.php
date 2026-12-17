<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Config;

use DateInvalidTimeZoneException;
use DateTimeZone;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;

use function is_finite;
use function preg_match;
use function str_contains;
use function trim;

/** Validates connection settings without replacing the application's configuration object. */
final class MysqlOptionValidator
{
    /** @throws InvalidMysqlConfigurationException When connection or pool settings are invalid */
    public static function validate(MysqlConfig $config): void
    {
        // A semicolon would end the setting inside the PDO data source name.
        if ('' === trim($config->host) || str_contains($config->host, "\0") || str_contains($config->host, ';')) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL host must be non-empty and contain no NUL bytes or semicolons.',
            );
        }

        if (1 > $config->port || 65535 < $config->port) {
            throw new InvalidMysqlConfigurationException('The MySQL TCP port must be between 1 and 65535.');
        }

        $database = $config->database;

        if (null !== $database && ('' === $database || str_contains($database, "\0") || str_contains($database, ';'))) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL database must be non-empty and contain no NUL bytes or semicolons when it is given.',
            );
        }

        if ('' === $config->username || str_contains($config->username, "\0")) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL username must be non-empty and contain no NUL bytes.',
            );
        }

        if (null !== $config->password && str_contains($config->password, "\0")) {
            throw new InvalidMysqlConfigurationException('The MySQL password must contain no NUL bytes.');
        }

        // The charset and collation are written into the connection's SET NAMES statement; \z refuses a final newline.
        if (1 !== preg_match('/^[A-Za-z0-9_]+\z/', $config->charset)) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL charset must consist of letters, digits, and underscores.',
            );
        }

        if (null !== $config->collation && 1 !== preg_match('/^[A-Za-z0-9_]+\z/', $config->collation)) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL collation must consist of letters, digits, and underscores.',
            );
        }

        // The time zone is written into the SET time_zone statement, and PHP converts dates to it.
        if (null !== $config->timezone) {
            $known = 1 === preg_match(
                '/^(?:[+-][0-9]{2}:[0-9]{2}|[A-Za-z][A-Za-z0-9_+-]*(?:\/[A-Za-z0-9_+-]+)*)\z/',
                $config->timezone,
            );

            try {
                new DateTimeZone($config->timezone);
            } catch (DateInvalidTimeZoneException) {
                $known = false;
            }

            if (!$known) {
                throw new InvalidMysqlConfigurationException(
                    'The MySQL time zone must be an offset such as +08:00 or a zone name such as UTC.',
                );
            }
        }

        if (1 > $config->connectTimeout) {
            throw new InvalidMysqlConfigurationException('The MySQL connect timeout must be at least one second.');
        }

        $statementTimeout = $config->statementTimeout;

        if (null !== $statementTimeout && (!is_finite($statementTimeout) || 0.001 > $statementTimeout)) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL statement timeout must be finite and at least 0.001 seconds when it is given.',
            );
        }

        if (1 > $config->poolOption->maxConnections()) {
            throw new InvalidMysqlConfigurationException('The MySQL pool must allow at least one connection.');
        }

        if (!is_finite($config->poolOption->waitTimeout()) || 0 > $config->poolOption->waitTimeout()) {
            throw new InvalidMysqlConfigurationException(
                'The MySQL pool wait timeout must be finite and non-negative.',
            );
        }

        if ($config->poolOption->capacity()->capacity() !== $config->poolOption->maxConnections()) {
            throw new InvalidMysqlConfigurationException('The MySQL pool capacity must match its connection limit.');
        }
    }
}
