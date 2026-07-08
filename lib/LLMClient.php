<?php
/**
 * LLMClient - OpenAI 兼容 Chat Completions 请求封装
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Utils\Helper;

class LLMClient
{
    /** @var array */
    private $config;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public static function fromOptions(): self
    {
        try {
            $options = Helper::options()->plugin('LLMSEOTagMeta');
        } catch (\Throwable $e) {
            $options = new \stdClass();
        }
        if (empty($options)) {
            $options = new \stdClass();
        }

        return new self([
            'api_endpoint' => isset($options->api_endpoint) ? (string)$options->api_endpoint : '',
            'api_key' => isset($options->api_key) ? (string)$options->api_key : '',
            'model' => isset($options->model) ? (string)$options->model : '',
            'timeout' => isset($options->timeout) ? (int)$options->timeout : 15,
            'connect_timeout' => isset($options->connect_timeout) ? (int)$options->connect_timeout : 10,
        ]);
    }

    public function chat(array $messages, array $options = []): array
    {
        $endpoint = isset($this->config['api_endpoint']) ? $this->config['api_endpoint'] : '';
        if (strpos($endpoint, 'https://') !== 0) {
            return ['ok' => false, 'error' => 'API Endpoint 必须以 https:// 开头', 'http_status' => 0];
        }

        $apiKey = isset($this->config['api_key']) ? $this->config['api_key'] : '';
        if (empty($apiKey)) {
            return ['ok' => false, 'error' => 'API Key 未配置', 'http_status' => 0];
        }

        $model = isset($this->config['model']) ? $this->config['model'] : '';
        $temperature = isset($options['temperature']) ? (float)$options['temperature'] : 0.7;
        $maxTokens = isset($options['max_tokens']) ? (int)$options['max_tokens'] : 300;
        $retryCount = isset($options['retry_count']) ? (int)$options['retry_count'] : 0;
        $timeout = isset($options['timeout']) ? (int)$options['timeout'] : (int)$this->config['timeout'];
        $connectTimeout = isset($options['connect_timeout']) ? (int)$options['connect_timeout'] : (int)$this->config['connect_timeout'];

        $body = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ];

        $retries = 0;
        $lastStatus = 0;
        $lastError = '';

        while (true) {
            $ch = curl_init($endpoint);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, max(1, $timeout));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, $connectTimeout));
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

            $response = curl_exec($ch);
            $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            $host = parse_url($endpoint, PHP_URL_HOST);
            $host = $host ?: 'unknown';

            if ($response === false) {
                $lastError = 'cURL error: ' . $curlError;
                $lastStatus = 0;
                error_log('[LLMSEOTagMeta] LLM request failed: ' . $lastError . ' host=' . $host);
                if ($retries < $retryCount) {
                    sleep(1);
                    $retries++;
                    continue;
                }
                break;
            }

            if ($httpStatus >= 200 && $httpStatus < 300) {
                $data = json_decode($response, true);
                if (!is_array($data)) {
                    return ['ok' => false, 'error' => '响应 JSON 解析失败', 'http_status' => $httpStatus];
                }
                $content = isset($data['choices'][0]['message']['content']) ? trim($data['choices'][0]['message']['content']) : '';
                if ($content === '') {
                    return ['ok' => false, 'error' => 'LLM 返回内容为空', 'http_status' => $httpStatus];
                }
                return ['ok' => true, 'content' => $content, 'http_status' => $httpStatus];
            }

            $lastStatus = $httpStatus;
            $lastError = 'HTTP error ' . $httpStatus;

            if (in_array($httpStatus, [429, 500, 502, 503, 504], true)) {
                error_log('[LLMSEOTagMeta] LLM request retryable: http_status=' . $httpStatus . ' host=' . $host);
                if ($retries < $retryCount) {
                    sleep(1);
                    $retries++;
                    continue;
                }
            } else {
                error_log('[LLMSEOTagMeta] LLM request failed: http_status=' . $httpStatus . ' host=' . $host);
            }
            break;
        }

        return ['ok' => false, 'error' => $lastError, 'http_status' => $lastStatus];
    }
}
