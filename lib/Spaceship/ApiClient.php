<?php

namespace Spaceship;

class ApiClient
{
    /**
     * Module version sent in the User-Agent header. Keep in step with whmcs.json.
     */
    const VERSION = '2.2.4';

    private $apiKey;
    private $apiSecret;
    private $testMode;
    private $baseUrl = 'https://spaceship.dev/api/v1';

    private $lastRequest;
    private $lastResponse;
    private $lastHeaders = [];

    /**
     * ApiClient constructor.
     *
     * Spaceship has no public sandbox, so Test Mode does not change the API host.
     * It is kept for configuration compatibility only.
     *
     * @param string $apiKey
     * @param string $apiSecret
     * @param bool $testMode
     */
    public function __construct($apiKey, $apiSecret, $testMode = false)
    {
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
        $this->testMode = (bool) $testMode;
    }

    /**
     * Send a request to the Spaceship API
     *
     * @param string $method GET, POST, PUT, PATCH, DELETE
     * @param string $endpoint API endpoint (e.g., /domains)
     * @param array $params Query parameters (GET) or JSON body (other methods)
     * @param string $action Optional action name for WHMCS logging
     * @return array|null API response
     * @throws \Exception
     */
    public function request($method, $endpoint, $params = [], $action = '')
    {
        $url = $this->baseUrl . $endpoint;
        $ch = \curl_init();

        $headers = [
            'X-API-Key: ' . $this->apiKey,
            'X-API-Secret: ' . $this->apiSecret,
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: WHMCS-Spaceship-Module/' . self::VERSION,
        ];

        $requestBody = '';
        if ($method === 'GET') {
            if (!empty($params)) {
                $url .= '?' . \http_build_query($params);
            }
        } elseif (\in_array($method, ['POST', 'PUT', 'PATCH'], true) || ($method === 'DELETE' && !empty($params))) {
            // DELETE /dns/records takes a JSON list as its body
            $requestBody = \json_encode($params);
            \curl_setopt($ch, \CURLOPT_POSTFIELDS, $requestBody);
        }

        $this->lastRequest = [
            'url' => $url,
            'method' => $method,
            'headers' => $headers,
            'body' => $params
        ];

        $this->lastHeaders = [];
        $responseHeaders = &$this->lastHeaders;

        \curl_setopt($ch, \CURLOPT_URL, $url);
        \curl_setopt($ch, \CURLOPT_RETURNTRANSFER, true);
        \curl_setopt($ch, \CURLOPT_CUSTOMREQUEST, $method);
        \curl_setopt($ch, \CURLOPT_HTTPHEADER, $headers);
        \curl_setopt($ch, \CURLOPT_SSL_VERIFYPEER, true);
        \curl_setopt($ch, \CURLOPT_SSL_VERIFYHOST, 2);
        \curl_setopt($ch, \CURLOPT_TIMEOUT, 30);
        \curl_setopt($ch, \CURLOPT_HEADERFUNCTION, function ($curl, $line) use (&$responseHeaders) {
            $pos = \strpos($line, ':');
            if ($pos !== false) {
                $responseHeaders[\strtolower(\trim(\substr($line, 0, $pos)))] = \trim(\substr($line, $pos + 1));
            }
            return \strlen($line);
        });

        $response = \curl_exec($ch);
        $httpCode = \curl_getinfo($ch, \CURLINFO_HTTP_CODE);
        $error = \curl_error($ch);
        \curl_close($ch);

        return $this->handleResponse($method, $response, $httpCode, $error, $action);
    }

    /**
     * Log and decode a response; throw on transport or HTTP errors.
     *
     * @param string $method
     * @param string|false $response Raw body
     * @param int $httpCode
     * @param string $error cURL error
     * @param string $action
     * @return array|null
     * @throws \Exception
     */
    protected function handleResponse($method, $response, $httpCode, $error, $action)
    {
        $this->lastResponse = [
            'httpCode' => $httpCode,
            'body' => $response,
            'headers' => $this->lastHeaders,
            'error' => $error
        ];

        // Log to WHMCS Module Log if function exists
        if (\function_exists('logModuleCall') && !empty($action)) {
            $processedResponse = \json_decode((string) $response, true);

            if (empty($response) && $httpCode >= 200 && $httpCode < 300) {
                $processedResponse = ['status' => 'success', 'http_code' => $httpCode, 'message' => 'Empty response (typical for 202/204)'];
                if (isset($this->lastHeaders['spaceship-async-operationid'])) {
                    $processedResponse['asyncOperationId'] = $this->lastHeaders['spaceship-async-operationid'];
                }
            } elseif (empty($response)) {
                $processedResponse = ['status' => 'error', 'http_code' => $httpCode, 'message' => 'Empty response from server'];
            }

            \logModuleCall(
                'spaceship',
                $action,
                $this->lastRequest,
                $response, // raw
                $processedResponse, // processed
                [$this->apiKey, $this->apiSecret] // Sensitive data to mask
            );
        }

        if ($error) {
            throw new \Exception("Spaceship API Curl Error: " . $error);
        }

        $result = \json_decode((string) $response, true);

        if ($httpCode >= 400) {
            throw new \Exception("Spaceship API Error ($httpCode): " . self::errorMessage($result));
        }

        return $result;
    }

    /**
     * Build a readable message from a Spaceship problem response,
     * including the per-field details of a validation error.
     *
     * @param mixed $result Decoded error body
     * @return string
     */
    public static function errorMessage($result)
    {
        $message = (\is_array($result) && isset($result['detail']) && $result['detail'] !== '')
            ? (string) $result['detail']
            : 'Unknown API Error';

        if (\is_array($result) && !empty($result['data']) && \is_array($result['data'])) {
            $fields = [];
            foreach ($result['data'] as $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $field = isset($item['field']) ? (string) $item['field'] : '';
                $details = isset($item['details']) ? (string) $item['details'] : '';
                if ($field !== '' || $details !== '') {
                    $fields[] = \trim($field . ': ' . $details, ': ');
                }
            }
            if (!empty($fields)) {
                $message .= ' (' . \implode('; ', $fields) . ')';
            }
        }

        return $message;
    }

    /**
     * Value of a header from the last response (case-insensitive), or null.
     *
     * @param string $name
     * @return string|null
     */
    public function getLastHeader($name)
    {
        $name = \strtolower($name);
        return isset($this->lastHeaders[$name]) ? $this->lastHeaders[$name] : null;
    }

    public function getLastRequest()
    {
        return $this->lastRequest;
    }

    public function getLastResponse()
    {
        return $this->lastResponse;
    }
}
