<?php

declare(strict_types=1);

namespace OtterAgents;

/**
 * A file the model reads with the message: a PDF, an image (png, jpeg, gif, webp) or text (txt,
 * csv, md, html, json, xml). Word, Excel and other files go converted to PDF or text.
 */
final class File
{
    /** The types the engine takes, by extension. */
    private const MEDIA_TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'txt' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown', 'html' => 'text/html', 'htm' => 'text/html',
        'json' => 'application/json', 'xml' => 'application/xml',
    ];

    /** @param string $data the file's bytes */
    public function __construct(
        public readonly string $name,
        public readonly string $mediaType,
        public readonly string $data,
    ) {
    }

    /** The file at $path. Its type comes from the extension unless $mediaType says it. */
    public static function read(string $path, ?string $mediaType = null): self
    {
        $name = basename($path);
        $mediaType ??= self::MEDIA_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        if ($mediaType === null) {
            throw new InvalidException("can't tell the type of $name from its extension: pass mediaType");
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new \RuntimeException("can't read $path");
        }
        return new self($name, $mediaType, $data);
    }

    /** The file as the engine gets it, in base64. */
    public function body(): array
    {
        return ['name' => $this->name, 'media_type' => $this->mediaType, 'data' => base64_encode($this->data)];
    }
}
