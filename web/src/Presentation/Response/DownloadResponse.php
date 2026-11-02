<?php

declare(strict_types=1);

namespace Presentation\Response;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Stream;

class DownloadResponse extends Response
{
    public function __construct(
        string $body,
        string $filename,
        int $size = 0,
        StatusCode $status = StatusCode::OK,
        array $headers = []
    ) {
        $headers['Content-Type'] = 'application/octet-stream';
        // A bare UTF-8 name is read as Latin-1 by the browser: "Présentation"
        // arrives as "PrÃ©sentation". The RFC 5987 form carries it intact, and
        // the plain one stays as an ASCII fallback for old clients.
        $headers['Content-Disposition'] = sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $filename),
            rawurlencode($filename)
        );
        $headers['Content-Length'] = $size > 0 ? (string) $size : (string) strlen($body);
        $headers['Cache-Control'] = 'no-cache, no-store, must-revalidate';
        $headers['Pragma'] = 'no-cache';
        $headers['Expires'] = '0';

        // Create a stream from the string content
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        parent::__construct($stream, $status, $headers);
    }
}
