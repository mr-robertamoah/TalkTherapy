<?php

namespace App\Support;

// SCRUM-424 (QA): whether a person is at a terminal -- not just "prompts are on" (`-n` off): a script piping "yes" into a
// command has prompts but no terminal. A class so tests can stand in for the terminal.
class Terminal
{
    public function attached(): bool
    {
        return defined('STDIN') && function_exists('stream_isatty') && stream_isatty(STDIN);
    }

    // SCRUM-572: the first line piped in on standard input, without its line ending -- e.g. a password given with
    // `--password-stdin` (piped into `docker run -i`). Null when there is none (nothing piped, or an empty stream).
    public function readLine(): ?string
    {
        if (! defined('STDIN')) {
            return null;
        }

        // At most 4095 bytes: far past any password the bootstrap accepts (72 bytes at most), so a longer line is moot.
        $line = fgets(STDIN, 4096);

        return $line === false ? null : rtrim($line, "\r\n");
    }
}
