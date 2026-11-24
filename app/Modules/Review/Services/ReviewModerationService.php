<?php

namespace App\Modules\Review\Services;

class ReviewModerationService
{
    public const SEVERITY_NONE = 'NONE';
    public const SEVERITY_LOW = 'LOW';
    public const SEVERITY_MEDIUM = 'MEDIUM';
    public const SEVERITY_HIGH = 'HIGH';

    public const CATEGORY_PROFANITY = 'PROFANITY';
    public const CATEGORY_INSULT = 'INSULT';
    public const CATEGORY_SPAM = 'SPAM';

    protected const SEVERITY_WEIGHT = [
        self::SEVERITY_NONE => 0,
        self::SEVERITY_LOW => 1,
        self::SEVERITY_MEDIUM => 2,
        self::SEVERITY_HIGH => 3,
    ];

    /**
     * Phân tích nội dung bình luận & tags để phát hiện ngôn từ tục tĩu, xúc phạm hoặc spam.
     *
     * @param string $comment
     * @param array<int, string> $tags
     * @return array{
     *   isFlagged: bool,
     *   severity: string,
     *   categories: array<int, string>,
     *   matchedTerms: array<int, string>,
     *   reason: string|null,
     *   checkedBy: string,
     *   checkedAt: string
     * }
     */
    public function analyze(string $comment, array $tags = []): array
    {
        $rawText = trim($comment . ' ' . implode(' ', $tags));
        $checkedAt = now()->toIso8601String();

        if ($rawText === '') {
            return $this->cleanResult($checkedAt);
        }

        $accentedLower = $this->normalizeAccented($rawText);
        $asciiNormalized = $this->normalizeAscii($rawText);
        $deobfuscatedAscii = $this->deobfuscate($rawText);

        $highestSeverity = self::SEVERITY_NONE;
        $categories = [];
        $matchedTerms = [];

        // 1. Khớp bộ từ điển tiếng Việt có dấu (tránh bắt nhầm đủ/đụ, lớn/lồn, cắt/cặc, đặt/địt)
        $accentedDict = (array) config('review_moderation.vietnamese_accented', []);
        foreach ($accentedDict as $severity => $categoryMap) {
            foreach ((array) $categoryMap as $category => $terms) {
                foreach ((array) $terms as $term) {
                    if ($this->containsWord($accentedLower, (string) $term)) {
                        $highestSeverity = $this->maxSeverity($highestSeverity, (string) $severity);
                        $categories[] = (string) $category;
                        $matchedTerms[] = (string) $term;
                    }
                }
            }
        }

        // 2. Khớp bộ từ/cụm từ không dấu, teencode, tiếng Anh & biến thể lách luật (d.m, v*l, c@c, f*ck)
        $asciiDict = (array) config('review_moderation.normalized_ascii', []);
        foreach ($asciiDict as $severity => $categoryMap) {
            foreach ((array) $categoryMap as $category => $terms) {
                foreach ((array) $terms as $term) {
                    $termStr = (string) $term;
                    if (
                        $this->containsWord($asciiNormalized, $termStr)
                        || $this->containsWord($deobfuscatedAscii, $termStr)
                    ) {
                        $highestSeverity = $this->maxSeverity($highestSeverity, (string) $severity);
                        $categories[] = (string) $category;
                        $matchedTerms[] = $termStr;
                    }
                }
            }
        }

        // 3. Kiểm tra pattern từ tục tĩu cố tình che bằng ký tự đặc biệt (f*ck, l*n, c@c, đ*t...)
        $obfuscatedPatterns = (array) config('review_moderation.obfuscated_patterns', []);
        foreach ($obfuscatedPatterns as $severity => $categoryMap) {
            foreach ((array) $categoryMap as $category => $patternMap) {
                foreach ((array) $patternMap as $label => $regex) {
                    if (preg_match((string) $regex, $rawText) === 1) {
                        $highestSeverity = $this->maxSeverity($highestSeverity, (string) $severity);
                        $categories[] = (string) $category;
                        $matchedTerms[] = (string) $label;
                    }
                }
            }
        }

        // 4. Kiểm tra pattern spam (URL quảng cáo, ký tự lặp bất thường)
        $spamPatterns = (array) config('review_moderation.spam_patterns', []);
        if (!empty($spamPatterns['url']) && preg_match((string) $spamPatterns['url'], $rawText) === 1) {
            $highestSeverity = $this->maxSeverity($highestSeverity, self::SEVERITY_MEDIUM);
            $categories[] = self::CATEGORY_SPAM;
            $matchedTerms[] = 'external_url';
        }
        if (!empty($spamPatterns['repeated_chars']) && preg_match((string) $spamPatterns['repeated_chars'], $rawText) === 1) {
            $highestSeverity = $this->maxSeverity($highestSeverity, self::SEVERITY_LOW);
            $categories[] = self::CATEGORY_SPAM;
            $matchedTerms[] = 'repeated_characters';
        }

        $categories = array_values(array_unique($categories));
        $dedupedTerms = [];
        foreach ($matchedTerms as $term) {
            $dedupKey = $this->stripVietnameseAccents(mb_strtolower($term, 'UTF-8'));
            if (!isset($dedupedTerms[$dedupKey])) {
                $dedupedTerms[$dedupKey] = $term;
            }
        }
        $matchedTerms = array_values($dedupedTerms);
        $isFlagged = $highestSeverity !== self::SEVERITY_NONE;

        return [
            'isFlagged' => $isFlagged,
            'severity' => $highestSeverity,
            'categories' => $categories,
            'matchedTerms' => $matchedTerms,
            'reason' => $isFlagged ? $this->buildReason($categories, $highestSeverity) : null,
            'checkedBy' => 'RULE_ENGINE',
            'dictHash' => $this->getDictionaryHash(),
            'checkedAt' => $checkedAt,
        ];
    }

    /**
     * Tính mã hash của bộ từ điển kiểm duyệt hiện tại để tự động quét lại (re-scan)
     * các bình luận cũ mỗi khi file config/review_moderation.php được cập nhật.
     */
    public function getDictionaryHash(): string
    {
        $raw = json_encode((array) config('review_moderation', []), JSON_UNESCAPED_UNICODE);

        return substr(md5($raw ?: 'default'), 0, 12);
    }

    /**
     * Kiểm tra kết quả phân tích có thuộc nhóm tự động ẩn ngay (Phương án 1A) không.
     *
     * @param array<string, mixed> $moderation
     */
    public function shouldAutoHide(array $moderation): bool
    {
        if (empty($moderation['isFlagged'])) {
            return false;
        }

        $autoHideLevels = array_map(
            'strtoupper',
            (array) config('review_moderation.auto_hide_severities', [self::SEVERITY_HIGH])
        );

        return in_array(strtoupper((string) ($moderation['severity'] ?? self::SEVERITY_NONE)), $autoHideLevels, true);
    }

    /**
     * Chuẩn hóa văn bản giữ nguyên dấu tiếng Việt: chữ thường, gom khoảng trắng, rút gọn chữ kéo dài.
     */
    protected function normalizeAccented(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        // Gom ký tự lặp >= 3 lần thành 1 lần để bắt dạng kéo dài (vd: "đéoooo", "lồnnnn")
        $collapsed = preg_replace('/([\p{L}])\1{2,}/u', '$1', $lower) ?? $lower;

        return trim(preg_replace('/\s+/u', ' ', $collapsed) ?? $collapsed);
    }

    /**
     * Chuẩn hóa văn bản khử dấu tiếng Việt sang ASCII.
     */
    protected function normalizeAscii(string $text): string
    {
        $lower = $this->normalizeAccented($text);
        $ascii = $this->stripVietnameseAccents($lower);

        return trim(preg_replace('/\s+/', ' ', $ascii) ?? $ascii);
    }

    /**
     * Khử các kiểu lách luật phổ biến: chèn dấu chấm/sao/gạch giữa các chữ cái ("d.m", "v*l", "f.u.c.k", "c@c", "l0n").
     */
    protected function deobfuscate(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $ascii = $this->stripVietnameseAccents($lower);

        // Chuyển ký tự leetspeak trong token chứa chữ cái (tránh biến số "500cc" thành chữ)
        $tokens = preg_split('/\s+/', $ascii) ?: [];
        $processed = [];

        foreach ($tokens as $token) {
            // Gom dạng từng ký tự tách nhau bằng dấu câu: d.m, v*l, c_c, f-u-c-k, đ!t
            if (preg_match('/[a-z]/', $token) === 1 && preg_match('/[.*_\-@!$0134]/', $token) === 1) {
                $clean = strtr($token, [
                    '@' => 'a',
                    '!' => 'i',
                    '$' => 's',
                    '0' => 'o',
                    '1' => 'i',
                    '3' => 'e',
                    '4' => 'a',
                ]);
                $clean = preg_replace('/[.*_\-\/\\\\|]+/', '', $clean) ?? $clean;
                $clean = preg_replace('/([a-z])\1{2,}/', '$1', $clean) ?? $clean;
                $processed[] = $clean;
            } else {
                $processed[] = $token;
            }
        }

        // Cũng xử lý trường hợp chèn khoảng trắng giữa 2-3 ký tự đơn lẻ ("d m", "v l", "d m m")
        $joined = implode(' ', $processed);
        $joined = preg_replace_callback(
            '/(?<![a-z0-9])([a-z](?:\s+[a-z]){1,3})(?![a-z0-9])/',
            static fn (array $m) => str_replace(' ', '', $m[1]),
            $joined
        ) ?? $joined;

        return trim(preg_replace('/\s+/', ' ', $joined) ?? $joined);
    }

    /**
     * Kiểm tra chuỗi có chứa từ/cụm từ theo đúng ranh giới từ Unicode (không dính substring).
     */
    protected function containsWord(string $haystack, string $needle): bool
    {
        $needle = trim($needle);
        if ($needle === '' || $haystack === '') {
            return false;
        }

        $quoted = preg_quote($needle, '/');
        // Cho phép nhiều khoảng trắng linh hoạt giữa các từ trong cụm
        $quoted = preg_replace('/\\\\\s+/', '\s+', $quoted) ?? $quoted;

        return preg_match('/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u', $haystack) === 1;
    }

    /**
     * Chọn mức độ nghiêm trọng cao hơn giữa hai mức.
     */
    protected function maxSeverity(string $current, string $candidate): string
    {
        $curWeight = self::SEVERITY_WEIGHT[$current] ?? 0;
        $candWeight = self::SEVERITY_WEIGHT[$candidate] ?? 0;

        return $candWeight > $curWeight ? $candidate : $current;
    }

    /**
     * Sinh mô tả lý do dễ hiểu bằng tiếng Việt cho giao diện kiểm duyệt Admin.
     *
     * @param array<int, string> $categories
     */
    protected function buildReason(array $categories, string $severity): string
    {
        $labels = [];
        if (in_array(self::CATEGORY_PROFANITY, $categories, true)) {
            $labels[] = 'ngôn từ tục tĩu/chửi thề';
        }
        if (in_array(self::CATEGORY_INSULT, $categories, true)) {
            $labels[] = 'ngôn từ xúc phạm/công kích';
        }
        if (in_array(self::CATEGORY_SPAM, $categories, true)) {
            $labels[] = 'nội dung spam/quảng cáo';
        }

        $detail = !empty($labels) ? implode(', ', $labels) : 'ngôn từ không phù hợp';
        $levelText = match ($severity) {
            self::SEVERITY_HIGH => 'mức độ nghiêm trọng (tự động ẩn)',
            self::SEVERITY_MEDIUM => 'mức độ trung bình (cần kiểm duyệt)',
            default => 'mức độ nhẹ (cần lưu ý)',
        };

        return "Phát hiện {$detail} — {$levelText}.";
    }

    /**
     * Trả kết quả sạch khi bình luận hợp lệ.
     *
     * @return array<string, mixed>
     */
    protected function cleanResult(string $checkedAt): array
    {
        return [
            'isFlagged' => false,
            'severity' => self::SEVERITY_NONE,
            'categories' => [],
            'matchedTerms' => [],
            'reason' => null,
            'checkedBy' => 'RULE_ENGINE',
            'dictHash' => $this->getDictionaryHash(),
            'checkedAt' => $checkedAt,
        ];
    }

    /**
     * Loại bỏ dấu tiếng Việt (kể cả chữ đ/Đ).
     */
    protected function stripVietnameseAccents(string $str): string
    {
        $map = [
            'à' => 'a', 'á' => 'a', 'ạ' => 'a', 'ả' => 'a', 'ã' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ậ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ặ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẹ' => 'e', 'ẻ' => 'e', 'ẽ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ệ' => 'e', 'ể' => 'e', 'ễ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ị' => 'i', 'ỉ' => 'i', 'ĩ' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ọ' => 'o', 'ỏ' => 'o', 'õ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ộ' => 'o', 'ổ' => 'o', 'ỗ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ợ' => 'o', 'ở' => 'o', 'ỡ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ụ' => 'u', 'ủ' => 'u', 'ũ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ự' => 'u', 'ử' => 'u', 'ữ' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỵ' => 'y', 'ỷ' => 'y', 'ỹ' => 'y',
            'đ' => 'd',
        ];

        return strtr($str, $map);
    }
}
