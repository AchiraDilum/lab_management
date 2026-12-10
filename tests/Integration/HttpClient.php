<?php

// A small browser for the integration tests. Each client has its own session cookie, never follows
// redirects by itself (so a test can check where a handler sends the user), and adds the session's
// CSRF token to every form it posts.
final class HttpClient
{
    public string $token = '';
    private CurlHandle $curl;

    public function __construct()
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEFILE     => '',  // keep this client's cookies in memory
            CURLOPT_TIMEOUT        => 15,
        ]);
    }

    public function get(string $path): HttpResponse
    {
        curl_setopt($this->curl, CURLOPT_HTTPGET, true);
        return $this->send($path);
    }

    // Sends the client's CSRF token unless $fields sets csrf_token itself.
    public function post(string $path, array $fields): HttpResponse
    {
        curl_setopt_array($this->curl, [
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => http_build_query($fields + ['csrf_token' => $this->token]),
        ]);
        return $this->send($path);
    }

    // Opens the page a redirect points to.
    public function follow(HttpResponse $response): HttpResponse
    {
        $location = $response->location();
        if ($location === null) {
            throw new RuntimeException("Expected a redirect, got HTTP {$response->status}.");
        }
        return $this->get($location);
    }

    // Reads the session's CSRF token from a page's form.
    public function refreshToken(string $page): void
    {
        $this->token = $this->get($page)->csrfToken() ?? '';
    }

    private function send(string $path): HttpResponse
    {
        curl_setopt($this->curl, CURLOPT_URL, TestApp::url($path));
        $raw = curl_exec($this->curl);
        if ($raw === false) {
            throw new RuntimeException('Request failed: ' . curl_error($this->curl));
        }
        $header_size = curl_getinfo($this->curl, CURLINFO_HEADER_SIZE);
        return new HttpResponse(
            curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE),
            substr($raw, 0, $header_size),
            substr($raw, $header_size)
        );
    }
}

// What the server sent back, plus readers for the three ways the views show results to the user.
final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        private readonly string $headers,
        public readonly string $body,
    ) {
    }

    public function location(): ?string
    {
        return preg_match('/^Location:\s*(.+?)\s*$/mi', $this->headers, $match) ? $match[1] : null;
    }

    // The success or error banner a view shows after a handler redirects back to it.
    public function flash(): ?string
    {
        $pattern = '/<p role="status"\s+class="[^"]*border-(?:success|danger)-800[^"]*">\s*(.*?)\s*<\/p>/s';
        return preg_match($pattern, $this->body, $match) ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5) : null;
    }

    // The error line on the sign-in and change-password pages.
    public function alert(): ?string
    {
        if (!preg_match('/role="alert"[^>]*>(.*?)<\/p>/s', $this->body, $match)) {
            return null;
        }
        $text = trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5));
        return $text === '' ? null : $text;
    }

    // Field errors of a form the view reopens: the JSON in its "const reopen = …;" line.
    public function formErrors(): array
    {
        if (!preg_match('/const reopen = (.*?);\s*$/m', $this->body, $match)) {
            return [];
        }
        return json_decode($match[1], true)['errors'] ?? [];
    }

    public function csrfToken(): ?string
    {
        return preg_match('/name="csrf_token" value="([^"]+)"/', $this->body, $match) ? $match[1] : null;
    }

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }
}
