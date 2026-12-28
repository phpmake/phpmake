<?php

declare(strict_types=1);

namespace PhpMake\Process;

/** Parses a command string into argv tokens without invoking a shell. */
final class CommandLineParser
{
    /** Rejects commands containing an unterminated single or double quote. */
    public static function hasBalancedQuotes(string $command): bool
    {
        $quote = null;
        $length = strlen($command);
        for ($i = 0; $i < $length; ++$i) {
            $character = $command[$i];
            if ($quote !== null) {
                if ($character === '\\' && $i + 1 < $length
                    && ($command[$i + 1] === $quote || $command[$i + 1] === '\\')) {
                    ++$i;
                    continue;
                }

                if ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
            }
        }

        return $quote === null;
    }

    /**
     * Tokenizes a command while preserving Windows path separators.
     *
     * @return list<string>
     */
    public static function tokenize(string $command): array
    {
        $argv = [];
        $token = '';
        $tokenStarted = false;
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; ++$i) {
            $character = $command[$i];

            if ($quote !== null) {
                if ($character === '\\' && $i + 1 < $length
                    && ($command[$i + 1] === $quote || $command[$i + 1] === '\\')) {
                    $token .= $command[++$i];
                } elseif ($character === $quote) {
                    $quote = null;
                } else {
                    $token .= $character;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
                $tokenStarted = true;
            } elseif (ctype_space($character)) {
                if ($tokenStarted) {
                    $argv[] = $token;
                    $token = '';
                    $tokenStarted = false;
                }
            } else {
                $token .= $character;
                $tokenStarted = true;
            }
        }

        if ($quote !== null) {
            throw new \InvalidArgumentException('Command contains an unbalanced quote.');
        }

        if ($tokenStarted) {
            $argv[] = $token;
        }

        return $argv;
    }
}
