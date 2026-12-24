<?php

declare(strict_types=1);

namespace G\Http\Emitter;

use Psr\Http\Message\{ResponseInterface, StreamInterface};
use InvalidArgumentException;
use RuntimeException;

class Emitter implements EmitterInterface
{
    public const ERROR_ON_HEADERS_SENT_IGNORE = 0;
    public const ERROR_ON_HEADERS_SENT_TRIGGER_WARNING = E_USER_WARNING;
    /**
     * @deprecated Triggering E_USER_ERROR is deprecated since PHP 8.4: this mode now throws
     *     a RuntimeException, exactly like ERROR_ON_HEADERS_SENT_THROW_EXCEPTION.
     */
    public const ERROR_ON_HEADERS_SENT_TRIGGER_ERROR = E_USER_ERROR;
    public const ERROR_ON_HEADERS_SENT_THROW_EXCEPTION = 1;

    protected const WILDCARD = '*';
    protected const HEADER_SET_COOKIE = 'set-cookie';
    protected const HEADER_CONTENT_LENGTH = 'content-length';
    protected const STATUS_PARTIAL_CONTENT = 206;

    /**
     * @var array<string,mixed>
     */
    protected array $options = [
        'errorOnHeadersSent' => self::ERROR_ON_HEADERS_SENT_THROW_EXCEPTION,
        'maxBufferLength' => 8192,
    ];

    /**
     * `bytes` is the only range unit defined by RFC 9110 (§14.1, case-insensitive);
     * a Content-Range in any other unit is left to the application and the body is
     * emitted as it is.
     */
    protected const REGEX_CONTENT_RANGE = '/^bytes[ \t]+(?P<start>\d+)-(?P<end>\d+)\/(?P<length>\d+|\*)$/iD';
    protected const STATUS_CODES_NO_BODY = ['1\d\d', '204', '205', '304'];

    /**
     * @param array<string,mixed> $options
     *
     * @throws InvalidArgumentException
     */
    public function __construct(array $options = [])
    {
        if (array_key_exists('maxBufferLength', $options)) {
            $maxBufferLength = $options['maxBufferLength'];
            if (!is_numeric($maxBufferLength) || (int) $maxBufferLength < 1) {
                throw new InvalidArgumentException('Option "maxBufferLength" must be a positive integer');
            }
            $options['maxBufferLength'] = (int) $maxBufferLength;
        }

        $this->options = array_merge($this->options, $options);
    }

    public function emit(ResponseInterface $response): void
    {
        if ($this->headersSent($filename, $line)) {
            $this->error('Unable to emit headers. Headers sent in file=' . $filename . ' on line=' . $line);
        } else {
            // Last: a Location or WWW-Authenticate header makes PHP forget the reason phrase
            $this->emitHeaders($response);
            $this->emitStatusLine($response);
        }

        $this->flush();
        $this->emitBody($response);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    /**
     * Emit the response status line
     *
     * @param ResponseInterface $response
     *
     * @return void
     */
    protected function emitStatusLine(ResponseInterface $response): void
    {
        $statusLine = sprintf(
            'HTTP/%s %d%s',
            $response->getProtocolVersion(),
            $response->getStatusCode(),
            $response->getReasonPhrase() ? ' ' . $response->getReasonPhrase() : ''
        );
        $this->sendHeader($statusLine, true, $response->getStatusCode());
    }

    /**
     * Emit the response headers
     *
     * @param ResponseInterface $response
     *
     * @return void
     */
    protected function emitHeaders(ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();
        // Something was already echoed: it is sent before the body, so the length is wrong.
        $strayOutput = $this->hasStrayOutput();

        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;
            $lowercaseName = strtolower($name);

            if ($strayOutput && $lowercaseName === self::HEADER_CONTENT_LENGTH) {
                continue;
            }

            // The first value replaces a header already set through header() (PHP defaults,
            // session...), except for cookies, which must all be kept.
            $replace = $lowercaseName !== self::HEADER_SET_COOKIE;
            // One line per value: joining them with commas would break Set-Cookie.
            foreach ($values as $value) {
                // PHP turns the status into 302 for Location and 401 for WWW-Authenticate
                // unless the code is given each time.
                $this->sendHeader($name . ': ' . $value, $replace, $statusCode);
                $replace = false;
            }
        }
    }

    /**
     * Tell whether an output buffer already holds something.
     */
    protected function hasStrayOutput(): bool
    {
        foreach (ob_get_status(true) as $buffer) {
            if (is_array($buffer) && ($buffer['buffer_used'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell whether the headers were already sent (wrapper around headers_sent()).
     *
     * @param-out string $filename
     * @param-out int $line
     */
    protected function headersSent(?string &$filename = null, ?int &$line = null): bool
    {
        return headers_sent($filename, $line);
    }

    /**
     * Send one raw header line (wrapper around header()).
     */
    protected function sendHeader(string $header, bool $replace, int $statusCode = 0): void
    {
        header($header, $replace, $statusCode);
    }

    /**
     * Flush the output buffer
     *
     * @return void
     */
    protected function flush(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }
    }

    /**
     * Emit the response body
     *
     * @param ResponseInterface $response
     *
     * @return void
     * @throws RuntimeException
     */
    protected function emitBody(ResponseInterface $response): void
    {
        $regexStatusCodesNoBody = '/^(?:' . implode('|', self::STATUS_CODES_NO_BODY) . ')$/';
        $statusCode = $response->getStatusCode();
        if (preg_match($regexStatusCodesNoBody, (string) $statusCode)) {
            return;
        }

        $body = $response->getBody();
        $range = $this->getRange($response);

        if ($range && $body->getSize() !== $range['size']) {
            $this->emitRange($body, $range['start'], $range['size']);
            return;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        while (!$body->eof()) {
            echo $body->read($this->options['maxBufferLength']);
        }
    }

    /**
     * Emit a part of the body, chunk by chunk. A stream may return less than what is asked.
     */
    protected function emitRange(StreamInterface $body, int $start, int $size): void
    {
        if ($body->isSeekable()) {
            $body->seek($start);
        } else {
            while ($start > 0 && !$body->eof()) {
                $start -= strlen($body->read(min($start, $this->options['maxBufferLength'])));
            }
        }

        while ($size > 0 && !$body->eof()) {
            $chunk = $body->read(min($size, $this->options['maxBufferLength']));
            $size -= strlen($chunk);
            echo $chunk;
        }
    }

    /**
     * @param ResponseInterface $response
     *
     * @return array{}|array{unit:string,start:int,end:int,length:int,size:int} Empty when there is
     *     no usable `bytes` range. RFC 9110 §14.4: the field has no meaning outside a 206 response
     *     (and a 416 one, which has no range to emit).
     */
    protected function getRange(ResponseInterface $response): array
    {
        if (
            $response->getStatusCode() !== self::STATUS_PARTIAL_CONTENT
            || !$response->hasHeader('Content-Range')
        ) {
            return [];
        }

        $contentRange = $response->getHeaderLine('Content-Range');
        if (!$contentRange || !preg_match(self::REGEX_CONTENT_RANGE, $contentRange, $matches)) {
            return [];
        }

        // A last position too large for an integer would make the size a float
        $range = [
            'unit' => 'bytes',
            'start' => (int) $matches['start'],
            'end' => min((int) $matches['end'], PHP_INT_MAX - 1),
            'length' => $matches['length'] !== self::WILDCARD ? (int) $matches['length'] : 0,
        ];

        // RFC 9110 §14.4: a range whose last position is before its first is invalid
        if ($range['end'] < $range['start']) {
            return [];
        }

        $range['size'] = $range['end'] - $range['start'] + 1;
        return $range;
    }

    /**
     * @param string $errorMessage
     *
     * @return void
     * @throws RuntimeException
     */
    protected function error(string $errorMessage): void
    {
        switch ($this->options['errorOnHeadersSent']) {
            case self::ERROR_ON_HEADERS_SENT_TRIGGER_WARNING:
                trigger_error($errorMessage, E_USER_WARNING);
                break;
            case self::ERROR_ON_HEADERS_SENT_TRIGGER_ERROR:
            case self::ERROR_ON_HEADERS_SENT_THROW_EXCEPTION:
                throw new RuntimeException($errorMessage);
            default:
                // Do nothing
        }
    }
}
