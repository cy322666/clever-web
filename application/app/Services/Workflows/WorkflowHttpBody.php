<?php

namespace App\Services\Workflows;

use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Utils;
use RuntimeException;

final class WorkflowHttpBody
{
    public const FORMATS = [
        'json' => 'JSON',
        'form' => 'Форма (x-www-form-urlencoded)',
        'multipart' => 'Поля и файлы (multipart/form-data)',
    ];
    public const MAX_BYTES = 1048576;

    /** Only the selected body participates in expression checks and execution. */
    public static function activeConfig(array $config): array
    {
        $format = $config['body_format'] ?? 'json';
        if ($format !== 'json') unset($config['body']);
        if ($format !== 'form') unset($config['form_fields']);
        if ($format !== 'multipart') unset($config['multipart_fields']);
        if (is_array($config['multipart_fields'] ?? null)) {
            foreach ($config['multipart_fields'] as $key => $field) {
                if (($field['type'] ?? null) === 'text') {
                    unset($config['multipart_fields'][$key]['filename'], $config['multipart_fields'][$key]['content_type']);
                }
            }
        }

        return $config;
    }

    public static function format(array $config): string
    {
        $format = $config['body_format'] ?? 'json';
        if (!is_string($format) || !array_key_exists($format, self::FORMATS)) {
            throw new RuntimeException('Выберите формат тела запроса.');
        }
        return $format;
    }

    public static function form(mixed $fields): string
    {
        if (!is_array($fields)) throw new RuntimeException('Параметры формы должны быть списком полей.');
        $pairs = [];
        $length = 0;
        foreach ($fields as $field) {
            $name = is_array($field) ? ($field['name'] ?? null) : null;
            if ((!is_string($name) && !is_int($name)) || trim((string) $name) === '') {
                throw new RuntimeException('Укажите название каждого параметра формы.');
            }
            $value = $field['value'] ?? '';
            if ((!is_scalar($value) && $value !== null) || (is_float($value) && !is_finite($value))) {
                throw new RuntimeException('Значение параметра формы должно быть текстом или числом, а не массивом или объектом.');
            }
            if (is_bool($value)) $value = $value ? '1' : '0';
            // Encode each pair separately: repeated names and names such as tags[] are preserved.
            $pair = urlencode((string) $name).'='.urlencode((string) ($value ?? ''));
            $length += strlen($pair) + ($pairs === [] ? 0 : 1);
            if ($length > self::MAX_BYTES) throw new RuntimeException('Тело запроса превышает 1 МБ.');
            $pairs[] = $pair;
        }
        return implode('&', $pairs);
    }

    public static function multipart(mixed $fields, bool $template = false): MultipartStream
    {
        if (!is_array($fields) || $fields === []) {
            throw new RuntimeException('Добавьте хотя бы одно поле multipart.');
        }

        $parts = [];
        $bytes = 0;
        foreach ($fields as $field) {
            $number = count($parts) + 1;
            if (!is_array($field) || !in_array($field['type'] ?? null, ['text', 'file'], true)) {
                throw new RuntimeException("Выберите тип поля №{$number}.");
            }
            $name = self::partName($field['name'] ?? null, $template, $number);
            $value = $field['value'] ?? '';
            if (!is_scalar($value) || (is_float($value) && !is_finite($value)) || !mb_check_encoding((string) $value, 'UTF-8')) {
                throw new RuntimeException("Укажите текст в UTF-8 в поле №{$number}.");
            }
            $value = is_bool($value) ? (string) (int) $value : (string) $value;
            $part = ['name' => $name, 'contents' => $value];
            // Bound many small fields before allocating a stream for every part.
            $bytes += strlen('Content-Disposition: form-data; name=""') + strlen($name) + strlen($value);
            if ($field['type'] === 'file') {
                $filename = self::partName($field['filename'] ?? null, $template, $number, true);
                $mime = $field['content_type'] ?? null;
                if ($template && is_string($mime) && preg_match('/^\{\{[^{}]+\}\}$/D', $mime)) {
                    $mime = 'text/plain';
                }
                if (!is_string($mime) || !preg_match('~^[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+(?:;[ ]*charset=[a-z0-9._-]+)?$~iD', $mime)) {
                    throw new RuntimeException("Укажите MIME-тип файла в поле №{$number}, например text/csv.");
                }
                $part['filename'] = $filename;
                $part['headers'] = ['Content-Type' => $mime];
                $bytes += strlen($filename) + strlen($mime);
            }
            if ($bytes > self::MAX_BYTES) throw new RuntimeException('Тело запроса превышает 1 МБ.');
            if (isset($part['filename'])) {
                $stream = Utils::streamFor(Utils::tryFopen('php://memory', 'w+b'));
                $stream->write($value);
                $stream->rewind();
                $part['contents'] = $stream;
            }
            $parts[] = $part;
        }

        // Guzzle owns the boundary and header encoding. Include both in the size limit.
        $body = new MultipartStream($parts);
        if ($body->getSize() > self::MAX_BYTES) throw new RuntimeException('Тело запроса превышает 1 МБ.');

        return $body;
    }

    private static function partName(mixed $value, bool $template, int $number, bool $file = false): string
    {
        $name = is_string($value) || is_int($value) ? (string) $value : '';
        // Quotes in a node reference belong to the expression, never to the header.
        $literal = $template ? preg_replace('/\{\{[^{}]+\}\}/u', 'x', $name) : $name;
        if (!is_string($literal) || trim($literal) === '' || !mb_check_encoding($literal, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F"\\\\]/', $literal) || ($file && str_contains($literal, '/'))) {
            throw new RuntimeException($file ? "Укажите корректное имя файла в поле №{$number}." : "Укажите корректное имя поля №{$number}.");
        }

        return $literal;
    }
}
