<?php
declare(strict_types=1);

/**
 * Bounded, CPU-only speech recognition. Converts an already downloaded MP3/WAV
 * into 16 kHz mono PCM. No new external API, credentials, or runtime downloads.
 */
final class WhisperTranscriber
{
    private const MAX_SECONDS = 120;
    private const MODEL = '/opt/whisper/ggml-tiny.bin';

    public static function transcribe(string $source, string $mime, callable $heartbeat): string
    {
        if (!is_file($source) || !is_readable($source)) {
            throw new InvalidArgumentException('Audio file is not readable');
        }
        $format = match ($mime) {
            'audio/mpeg' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            default => throw new InvalidArgumentException('Unsupported audio format')
        };
        if (!is_executable('/usr/bin/ffmpeg') || !is_executable('/opt/whisper/whisper-cli') || !is_readable(self::MODEL)) {
            throw new RuntimeException('Whisper runtime is not installed');
        }
        $dir = sys_get_temp_dir() . '/smartasset-audio-' . bin2hex(random_bytes(16));
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Unable to allocate audio workspace');
        }
        $wav = $dir . '/audio.wav';
        $prefix = $dir . '/transcript';
        try {
            $heartbeat();
            // Restrict protocols and demuxers; decode at most 121 seconds.
            self::run([
                '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
                '-protocol_whitelist', 'file,pipe', '-f', $format,
                '-i', $source, '-vn', '-threads', '1', '-ac', '1', '-ar', '16000',
                '-c:a', 'pcm_s16le', '-t', (string) (self::MAX_SECONDS + 1),
                '-y', $wav
            ], 45, $heartbeat, true);
            $size = @filesize($wav);
            if ($size === false || $size < 100) {
                throw new InvalidArgumentException('Audio contains no decodable samples');
            }
            // PCM data = 32000 bytes per second; allow small WAV headers.
            if ($size > self::MAX_SECONDS * 32000 + 4096) {
                throw new InvalidArgumentException('Audio exceeds the 120-second transcription demo limit');
            }
            self::run([
                '/opt/whisper/whisper-cli', '-m', self::MODEL, '-f', $wav,
                '-l', 'auto', '-t', '1', '-nt', '-otxt', '-of', $prefix
            ], 240, $heartbeat);
            $transcript = @file_get_contents($prefix . '.txt');
            if (!is_string($transcript) || trim($transcript) === '') {
                throw new InvalidArgumentException('No speech was transcribed');
            }
            return trim($transcript);
        } finally {
            foreach ([$wav, $prefix . '.txt'] as $path) {
                if (is_file($path)) @unlink($path);
            }
            @rmdir($dir);
        }
    }

    private static function run(array $argv, int $timeout, callable $heartbeat, bool $invalidInput = false): void
    {
        // Array-form proc_open bypasses shell parsing. File arguments are never interpolated into commands.
        $process = proc_open($argv, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w']
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start speech recognition process');
        }
        $start = microtime(true);
        $last = $start;
        $exitCode = -1;
        try {
            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                $now = microtime(true);
                if ($now - $start > $timeout) {
                    throw new RuntimeException('Speech recognition process timed out');
                }
                if ($now - $last >= 10) {
                    $heartbeat(); // Refresh the DB claim and SQS visibility while inference runs.
                    $last = $now;
                }
                usleep(200000);
            }
        } finally {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 15);
                usleep(200000);
                if (proc_get_status($process)['running']) proc_terminate($process, 9);
            }
            $closedCode = proc_close($process);
            if ($exitCode === -1) $exitCode = $closedCode;
        }
        if ($exitCode !== 0) {
            if ($invalidInput) throw new InvalidArgumentException('Unable to decode the uploaded audio');
            throw new RuntimeException('Whisper failed to transcribe the audio (exit ' . $exitCode . ')');
        }
        $heartbeat();
    }
}
