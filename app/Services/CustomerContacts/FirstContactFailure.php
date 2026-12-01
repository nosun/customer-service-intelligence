<?php

namespace App\Services\CustomerContacts;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/** Safe diagnostics: never persist exception messages, query strings, headers or credentials. */
class FirstContactFailure
{
    public static function describe(string $stage, Throwable $error): array
    {
        $result = ['stage' => $stage, 'error_type' => class_basename($error),
            'root_error_type' => class_basename($error), 'retryable_read_failure' => false,
            'endpoint' => null, 'curl_errno' => null];
        $current = $error;
        for ($depth = 0; $current !== null && $depth < 8; $depth++, $current = $current->getPrevious()) {
            $result['root_error_type'] = class_basename($current);
            if (($current instanceof ConnectionException || $current instanceof ConnectException || $current instanceof NetworkException)
                && ! in_array($stage, ['gmail_send', 'console_note', 'send_reconciliation'], true)) {
                $result['retryable_read_failure'] = true;
            }
            if ($current instanceof RequestException || $current instanceof ConnectException || $current instanceof NetworkException) {
                $uri = $current->getRequest()->getUri();
                if (in_array($uri->getHost(), ['api.helpdesk.com', 'console-new.seawavetech.com'], true)) {
                    $result['endpoint'] = $uri->getScheme().'://'.$uri->getHost().$uri->getPath();
                }
                $errno = method_exists($current, 'getHandlerContext') ? ($current->getHandlerContext()['errno'] ?? null) : null;
                if (is_int($errno)) {
                    $result['curl_errno'] = $errno;
                }
            }
        }

        return $result;
    }
}
