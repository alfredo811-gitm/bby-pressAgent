<?php
/**
 * MyBB AI PressAgent - Multi-Provider LLM Client
 *
 * Supports:
 * - openai      : OpenAI Chat Completions API
 * - anthropic   : Anthropic Messages API (Claude)
 * - gemini      : Google Gemini generateContent API
 * - groq        : Groq OpenAI-compatible API
 * - openrouter  : OpenRouter OpenAI-compatible API
 * - ollama      : Local Ollama / custom OpenAI-compatible endpoint
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

class AIPressAgent_LLM_Client
{
    /** @var array */
    protected $config = array();

    /**
     * @param array $config Plugin settings array (normally $mybb->settings)
     */
    public function __construct(array $config = array())
    {
        $this->config = $config;
    }

    /**
     * Return default model per provider when none is explicitly configured.
     *
     * @param string $provider
     * @return string
     */
    public static function getDefaultModel($provider)
    {
        $defaults = array(
            'openai'     => 'gpt-4o-mini',
            'anthropic'  => 'claude-3-5-haiku-latest',
            'gemini'     => 'gemini-2.0-flash',
            'groq'       => 'llama-3.3-70b-versatile',
            'openrouter' => 'openai/gpt-4o-mini',
            'ollama'     => 'llama3.2',
        );

        $provider = strtolower(trim((string)$provider));
        return isset($defaults[$provider]) ? $defaults[$provider] : 'gpt-4o-mini';
    }

    /**
     * Return default endpoint base URL per provider.
     *
     * @param string $provider
     * @return string
     */
    public static function getDefaultBaseUrl($provider)
    {
        $urls = array(
            'openai'     => 'https://api.openai.com/v1',
            'anthropic'  => 'https://api.anthropic.com/v1',
            'gemini'     => 'https://generativelanguage.googleapis.com/v1beta',
            'groq'       => 'https://api.groq.com/openai/v1',
            'openrouter' => 'https://openrouter.ai/api/v1',
            'ollama'     => 'http://127.0.0.1:11434/v1',
        );

        $provider = strtolower(trim((string)$provider));
        return isset($urls[$provider]) ? $urls[$provider] : $urls['openai'];
    }

    /**
     * Execute a chat completion request across any supported provider.
     *
     * @param array $messages Array of ['role' => 'system|user|assistant', 'content' => '...']
     * @param array $options  Optional overrides: provider, model, api_key, base_url, temperature, max_tokens, json_mode
     * @return array ['ok' => bool, 'content' => string, 'provider' => string, 'model' => string, 'prompt_tokens' => int, 'completion_tokens' => int, 'latency_ms' => int, 'error' => string|null]
     */
    public function chat(array $messages, array $options = array())
    {
        $provider = isset($options['provider']) && $options['provider'] !== ''
            ? strtolower(trim((string)$options['provider']))
            : strtolower(trim((string)$this->getSetting('ai_pressagent_provider', 'openai')));

        $model = isset($options['model']) && trim((string)$options['model']) !== ''
            ? trim((string)$options['model'])
            : trim((string)$this->getSetting('ai_pressagent_model', ''));

        if ($model === '') {
            $model = self::getDefaultModel($provider);
        }

        $apiKey = isset($options['api_key'])
            ? trim((string)$options['api_key'])
            : trim((string)$this->getSetting('ai_pressagent_api_key', ''));

        $customUrl = isset($options['base_url'])
            ? trim((string)$options['base_url'])
            : trim((string)$this->getSetting('ai_pressagent_base_url', ''));

        $baseUrl = $customUrl !== '' ? rtrim($customUrl, '/') : self::getDefaultBaseUrl($provider);

        $temperature = isset($options['temperature'])
            ? (float)$options['temperature']
            : (float)$this->getSetting('ai_pressagent_temperature', 0.5);
        $temperature = max(0.0, min(2.0, $temperature));

        $maxTokens = isset($options['max_tokens'])
            ? (int)$options['max_tokens']
            : (int)$this->getSetting('ai_pressagent_max_tokens', 900);
        if ($maxTokens < 64) {
            $maxTokens = 64;
        }

        $timeout = (int)$this->getSetting('ai_pressagent_timeout', 30);
        if ($timeout < 5) {
            $timeout = 25;
        }

        $jsonMode = !empty($options['json_mode']);

        if ($provider !== 'ollama' && $apiKey === '') {
            return array(
                'ok'                => false,
                'content'           => '',
                'provider'          => $provider,
                'model'             => $model,
                'prompt_tokens'     => 0,
                'completion_tokens' => 0,
                'latency_ms'        => 0,
                'error'             => 'API key is missing for provider "' . $provider . '". Configure it in Admin CP -> Settings -> MyBB AI PressAgent.',
            );
        }

        $startTime = microtime(true);

        if ($provider === 'anthropic') {
            $result = $this->requestAnthropic($baseUrl, $apiKey, $model, $messages, $temperature, $maxTokens, $timeout);
        } elseif ($provider === 'gemini') {
            $result = $this->requestGemini($baseUrl, $apiKey, $model, $messages, $temperature, $maxTokens, $timeout, $jsonMode);
        } else {
            $result = $this->requestOpenAICompatible($provider, $baseUrl, $apiKey, $model, $messages, $temperature, $maxTokens, $timeout, $jsonMode);
        }

        $result['provider']   = $provider;
        $result['model']      = $model;
        $result['latency_ms'] = (int)round((microtime(true) - $startTime) * 1000);

        return $result;
    }

    /**
     * OpenAI / Groq / OpenRouter / Ollama Chat Completions format.
     */
    protected function requestOpenAICompatible($provider, $baseUrl, $apiKey, $model, array $messages, $temperature, $maxTokens, $timeout, $jsonMode)
    {
        $endpoint = rtrim($baseUrl, '/') . '/chat/completions';

        $payload = array(
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $maxTokens,
        );

        if ($jsonMode && in_array($provider, array('openai', 'groq', 'openrouter'), true)) {
            $payload['response_format'] = array('type' => 'json_object');
        }

        $headers = array(
            'Content-Type: application/json',
        );
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        if ($provider === 'openrouter') {
            $siteUrl = $this->getSetting('bburl', 'http://localhost');
            $siteName = $this->getSetting('bbname', 'MyBB Forum');
            $headers[] = 'HTTP-Referer: ' . $siteUrl;
            $headers[] = 'X-Title: ' . $siteName;
        }

        $http = $this->postJson($endpoint, $payload, $headers, $timeout);
        if (!$http['ok']) {
            return $this->buildError($http['error']);
        }

        $decoded = json_decode($http['body'], true);
        if (!is_array($decoded)) {
            return $this->buildError('Invalid JSON response from provider: ' . substr((string)$http['body'], 0, 220));
        }

        if (isset($decoded['error'])) {
            $msg = is_array($decoded['error']) && isset($decoded['error']['message'])
                ? $decoded['error']['message']
                : json_encode($decoded['error']);
            return $this->buildError('Provider error: ' . $msg);
        }

        $content = '';
        if (isset($decoded['choices'][0]['message']['content'])) {
            $content = (string)$decoded['choices'][0]['message']['content'];
        }

        $promptTokens = isset($decoded['usage']['prompt_tokens']) ? (int)$decoded['usage']['prompt_tokens'] : 0;
        $completionTokens = isset($decoded['usage']['completion_tokens']) ? (int)$decoded['usage']['completion_tokens'] : 0;

        return array(
            'ok'                => true,
            'content'           => trim($content),
            'prompt_tokens'     => $promptTokens,
            'completion_tokens' => $completionTokens,
            'error'             => null,
        );
    }

    /**
     * Anthropic Claude Messages API.
     */
    protected function requestAnthropic($baseUrl, $apiKey, $model, array $messages, $temperature, $maxTokens, $timeout)
    {
        $endpoint = rtrim($baseUrl, '/') . '/messages';

        $systemParts = array();
        $chatMessages = array();

        foreach ($messages as $m) {
            $role = isset($m['role']) ? $m['role'] : 'user';
            $text = isset($m['content']) ? (string)$m['content'] : '';
            if ($role === 'system') {
                $systemParts[] = $text;
            } else {
                $chatMessages[] = array(
                    'role'    => ($role === 'assistant') ? 'assistant' : 'user',
                    'content' => $text,
                );
            }
        }

        if (empty($chatMessages)) {
            $chatMessages[] = array('role' => 'user', 'content' => 'Hello');
        }

        $payload = array(
            'model'       => $model,
            'max_tokens'  => $maxTokens,
            'temperature' => min(1.0, $temperature),
            'messages'    => $chatMessages,
        );
        if (!empty($systemParts)) {
            $payload['system'] = implode("\n\n", $systemParts);
        }

        $headers = array(
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        );

        $http = $this->postJson($endpoint, $payload, $headers, $timeout);
        if (!$http['ok']) {
            return $this->buildError($http['error']);
        }

        $decoded = json_decode($http['body'], true);
        if (!is_array($decoded)) {
            return $this->buildError('Invalid JSON response from Anthropic.');
        }

        if (isset($decoded['error'])) {
            $msg = isset($decoded['error']['message']) ? $decoded['error']['message'] : json_encode($decoded['error']);
            return $this->buildError('Anthropic error: ' . $msg);
        }

        $textOut = '';
        if (!empty($decoded['content']) && is_array($decoded['content'])) {
            foreach ($decoded['content'] as $block) {
                if (isset($block['type']) && $block['type'] === 'text' && isset($block['text'])) {
                    $textOut .= $block['text'];
                }
            }
        }

        $promptTokens = isset($decoded['usage']['input_tokens']) ? (int)$decoded['usage']['input_tokens'] : 0;
        $completionTokens = isset($decoded['usage']['output_tokens']) ? (int)$decoded['usage']['output_tokens'] : 0;

        return array(
            'ok'                => true,
            'content'           => trim($textOut),
            'prompt_tokens'     => $promptTokens,
            'completion_tokens' => $completionTokens,
            'error'             => null,
        );
    }

    /**
     * Google Gemini generateContent API.
     */
    protected function requestGemini($baseUrl, $apiKey, $model, array $messages, $temperature, $maxTokens, $timeout, $jsonMode)
    {
        $endpoint = rtrim($baseUrl, '/') . '/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);

        $systemParts = array();
        $contents = array();

        foreach ($messages as $m) {
            $role = isset($m['role']) ? $m['role'] : 'user';
            $text = isset($m['content']) ? (string)$m['content'] : '';
            if ($role === 'system') {
                $systemParts[] = $text;
            } else {
                $contents[] = array(
                    'role'  => ($role === 'assistant') ? 'model' : 'user',
                    'parts' => array(array('text' => $text)),
                );
            }
        }

        if (empty($contents)) {
            $contents[] = array(
                'role'  => 'user',
                'parts' => array(array('text' => 'Hello')),
            );
        }

        $generationConfig = array(
            'temperature'     => $temperature,
            'maxOutputTokens' => $maxTokens,
        );
        if ($jsonMode) {
            $generationConfig['responseMimeType'] = 'application/json';
        }

        $payload = array(
            'contents'         => $contents,
            'generationConfig' => $generationConfig,
        );

        if (!empty($systemParts)) {
            $payload['systemInstruction'] = array(
                'parts' => array(array('text' => implode("\n\n", $systemParts))),
            );
        }

        $headers = array('Content-Type: application/json');
        $http = $this->postJson($endpoint, $payload, $headers, $timeout);
        if (!$http['ok']) {
            return $this->buildError($http['error']);
        }

        $decoded = json_decode($http['body'], true);
        if (!is_array($decoded)) {
            return $this->buildError('Invalid JSON response from Gemini.');
        }

        if (isset($decoded['error'])) {
            $msg = isset($decoded['error']['message']) ? $decoded['error']['message'] : json_encode($decoded['error']);
            return $this->buildError('Gemini error: ' . $msg);
        }

        $textOut = '';
        if (isset($decoded['candidates'][0]['content']['parts']) && is_array($decoded['candidates'][0]['content']['parts'])) {
            foreach ($decoded['candidates'][0]['content']['parts'] as $part) {
                if (isset($part['text'])) {
                    $textOut .= $part['text'];
                }
            }
        }

        $promptTokens = isset($decoded['usageMetadata']['promptTokenCount']) ? (int)$decoded['usageMetadata']['promptTokenCount'] : 0;
        $completionTokens = isset($decoded['usageMetadata']['candidatesTokenCount']) ? (int)$decoded['usageMetadata']['candidatesTokenCount'] : 0;

        return array(
            'ok'                => true,
            'content'           => trim($textOut),
            'prompt_tokens'     => $promptTokens,
            'completion_tokens' => $completionTokens,
            'error'             => null,
        );
    }

    /**
     * Perform HTTP POST with cURL and stream-context fallback.
     *
     * @param string $url
     * @param array  $payload
     * @param array  $headers
     * @param int    $timeout
     * @return array ['ok' => bool, 'status' => int, 'body' => string, 'error' => string|null]
     */
    protected function postJson($url, array $payload, array $headers, $timeout)
    {
        $jsonBody = json_encode($payload);
        if ($jsonBody === false) {
            return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to encode request payload to JSON.');
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $timeout));
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno !== 0 || $body === false) {
                return array(
                    'ok'     => false,
                    'status' => $status,
                    'body'   => '',
                    'error'  => 'HTTP transport error (' . $errno . '): ' . $err,
                );
            }

            if ($status >= 400) {
                $errSnippet = substr(trim((string)$body), 0, 350);
                return array(
                    'ok'     => false,
                    'status' => $status,
                    'body'   => (string)$body,
                    'error'  => 'HTTP ' . $status . ' from AI provider: ' . $errSnippet,
                );
            }

            return array(
                'ok'     => true,
                'status' => $status,
                'body'   => (string)$body,
                'error'  => null,
            );
        }

        $context = stream_context_create(array(
            'http' => array(
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers) . "\r\n",
                'content'       => $jsonBody,
                'timeout'       => $timeout,
                'ignore_errors' => true,
            ),
        ));

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return array(
                'ok'     => false,
                'status' => 0,
                'body'   => '',
                'error'  => 'HTTP request failed (cURL unavailable and allow_url_fopen stream failed).',
            );
        }

        $status = 200;
        if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])) {
            if (preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) {
                $status = (int)$m[1];
            }
        }

        if ($status >= 400) {
            return array(
                'ok'     => false,
                'status' => $status,
                'body'   => (string)$body,
                'error'  => 'HTTP ' . $status . ' from AI provider: ' . substr(trim((string)$body), 0, 350),
            );
        }

        return array(
            'ok'     => true,
            'status' => $status,
            'body'   => (string)$body,
            'error'  => null,
        );
    }

    /**
     * Extract JSON object safely from LLM output (handles markdown code fences).
     *
     * @param string $raw
     * @return array|null
     */
    public static function extractJsonObject($raw)
    {
        $clean = trim((string)$raw);
        if ($clean === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $clean, $m)) {
            $clean = $m[1];
        } elseif (preg_match('/(\{.*\})/s', $clean, $m)) {
            $clean = $m[1];
        }

        $decoded = json_decode($clean, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Read configuration setting with fallback.
     */
    protected function getSetting($key, $default = '')
    {
        return isset($this->config[$key]) ? $this->config[$key] : $default;
    }

    /**
     * Build uniform error array.
     */
    protected function buildError($message)
    {
        return array(
            'ok'                => false,
            'content'           => '',
            'prompt_tokens'     => 0,
            'completion_tokens' => 0,
            'error'             => (string)$message,
        );
    }
}
