<?php

namespace App\Services\Lark;

class LarkMeetingUrlParser
{
    /**
     * Allowed Lark hostnames.
     */
    const ALLOWED_HOSTS = [
        'applink.larksuite.com',
        'vc.larksuite.com',
        'applink.larkoffice.com',
        'vc.larkoffice.com',
    ];

    /**
     * Parse a Lark URL and return extracted meeting identifiers.
     *
     * @param string $url The provided URL
     * @return array{type: 'meetingId'|'minuteToken'|'', id: string, valid: bool, error: ?string}
     */
    public static function parse(string $url): array
    {
        $parsed = parse_url(trim($url));

        if (!$parsed || !isset($parsed['host'])) {
            return [
                'type' => '',
                'id' => '',
                'valid' => false,
                'error' => 'INVALID_LARK_URL'
            ];
        }

        $host = strtolower($parsed['host']);

        // Verify host against allowed Lark/Feishu hosts (including larkoffice.com)
        $isAllowed = str_ends_with($host, 'larksuite.com')
            || str_ends_with($host, 'larkoffice.com')
            || str_ends_with($host, 'feishu.cn')
            || str_ends_with($host, 'feishu.net');

        if (!$isAllowed) {
            return [
                'type' => '',
                'id' => '',
                'valid' => false,
                'error' => 'UNSUPPORTED_LARK_HOST'
            ];
        }

        // 1. Check for Minute Token in Path FIRST (most reliable for web URLs)
        // e.g., https://vc.larksuite.com/minutes/obcnxxxxxxxxxxxx
        //       https://company.larkoffice.com/minutes/detail/obcnxxxxxxxxxxxx
        //       https://company.feishu.cn/minutes/obcnxxxxxxxxxxxx?from=minutes
        if (isset($parsed['path']) && preg_match('/\/minutes\/(?:detail\/|share\/|me\/)?([a-zA-Z0-9_-]{6,})/i', $parsed['path'], $matches)) {
            $token = $matches[1];
            if ($token && !in_array(strtolower($token), ['detail', 'share', 'me', 'home', 'recent', 'open', 'list'], true)) {
                return [
                    'type' => 'minuteToken',
                    'id' => $token,
                    'valid' => true,
                    'error' => null
                ];
            }
        }

        // 2. Check for Minute Token in query string (e.g. applink ?minute_token=xxx or ?_lark_minute_token=xxx or ?token=xxx)
        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $queryParams);
            $token = $queryParams['minute_token'] ?? $queryParams['_lark_minute_token'] ?? $queryParams['token'] ?? null;
            if (is_string($token) && strlen($token) > 5) {
                return [
                    'type' => 'minuteToken',
                    'id' => $token,
                    'valid' => true,
                    'error' => null
                ];
            }
        }

        // 3. Check for Meeting ID in query string (e.g., ?meetingId=123456 or ?meeting_id=123456)
        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $queryParams);
            $meetingId = $queryParams['meetingId'] ?? $queryParams['meeting_id'] ?? null;
            if (is_string($meetingId) && ctype_digit($meetingId)) {
                return [
                    'type' => 'meetingId',
                    'id' => $meetingId,
                    'valid' => true,
                    'error' => null
                ];
            }
        }

        // 4. Check for Meeting ID in path /j/123456 or /meeting/123456
        if (isset($parsed['path']) && preg_match('/\/(?:j|meeting)\/(\d+)/i', $parsed['path'], $matches)) {
            $meetingId = $matches[1];
            return [
                'type' => 'meetingId',
                'id' => $meetingId,
                'valid' => true,
                'error' => null
            ];
        }

        return [
            'type' => '',
            'id' => '',
            'valid' => false,
            'error' => 'MEETING_ID_NOT_FOUND'
        ];
    }
}
