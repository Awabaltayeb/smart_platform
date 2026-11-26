<?php

function normalizeArabicText(string $text): string
{
    $text = mb_strtolower(trim($text), 'UTF-8');
    $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);
    $text = str_replace(['أ', 'إ', 'آ'], 'ا', $text);
    $text = str_replace('ة', 'ه', $text);
    $text = str_replace('ى', 'ي', $text);
    $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim($text);
}

function smartLocalGrade(string $modelAnswer, string $studentAnswer, int $maxPoints): array
{
    $normModel = normalizeArabicText($modelAnswer);
    $normStudent = normalizeArabicText($studentAnswer);

    if ($normStudent === '') {
        return ['score' => 0, 'feedback' => 'لم يتم كتابة إجابة لهذا السؤال.'];
    }
    if ($normModel === '') {
        return ['score' => $maxPoints, 'feedback' => 'تم قبول الإجابة لعدم تحديد نموذج إجابة مقيد.'];
    }
    if ($normStudent === $normModel) {
        return ['score' => $maxPoints, 'feedback' => 'إجابة ممتازة ومطابقة تماماً للإجابة النموذجية.'];
    }

    $stopWords = ['في', 'من', 'على', 'إلى', 'الى', 'عن', 'أن', 'ان', 'هو', 'هي', 'ما', 'لا', 'أو', 'او', 'و', 'ثم', 'بين', 'كل', 'هذا', 'هذه', 'التي', 'الذي', 'the', 'is', 'are', 'of', 'and', 'to', 'in', 'a'];
    $modelWords = array_values(array_filter(explode(' ', $normModel), fn($w) => mb_strlen($w, 'UTF-8') >= 2 && !in_array($w, $stopWords, true)));
    $studentWords = array_values(array_filter(explode(' ', $normStudent), fn($w) => mb_strlen($w, 'UTF-8') >= 2 && !in_array($w, $stopWords, true)));

    $keywordRatio = 0.0;
    if (!empty($modelWords)) {
        $matched = 0;
        foreach (array_unique($modelWords) as $mw) {
            foreach ($studentWords as $sw) {
                if ($mw === $sw || (mb_strlen($mw, 'UTF-8') >= 4 && str_contains($sw, $mw))) {
                    $matched++;
                    break;
                }
            }
        }
        $keywordRatio = $matched / count(array_unique($modelWords));
    }

    similar_text($normModel, $normStudent, $simPercent);
    $simRatio = $simPercent / 100.0;

    $finalRatio = min(1.0, ($keywordRatio * 0.7) + ($simRatio * 0.3));
    if ($finalRatio >= 0.85) {
        $finalRatio = 1.0;
    }

    $score = round($finalRatio * $maxPoints * 2) / 2;
    $score = max(0, min($maxPoints, $score));

    if ($score >= $maxPoints * 0.8) {
        $fb = 'إجابة ممتازة تغطي معظم الأفكار الأساسية المطلوبة.';
    } elseif ($score >= $maxPoints * 0.5) {
        $fb = 'إجابة مقبولة جزئياً، لكنها تفتقر لبعض النقاط الأساسية في الإجابة النموذجية.';
    } elseif ($score > 0) {
        $fb = 'إجابة ضعيفة وتحتوي على جزء بسيط فقط من المفهوم المطلوب.';
    } else {
        $fb = 'الإجابة غير مطابقة للإجابة النموذجية المطلوبة.';
    }

    return ['score' => $score, 'feedback' => $fb];
}

function callExternalAI(string $provider, string $apiKey, array $essayItems): ?array
{
    if ($apiKey === '' || !function_exists('curl_init') || empty($essayItems)) {
        return null;
    }

    $promptData = json_encode($essayItems, JSON_UNESCAPED_UNICODE);
    $instruction = "أنت مصحح أكاديمي ذكي وعادل. قم بتصحيح إجابات الطالب التالية مقارنة بالإجابة النموذجية لكل سؤال، وأرجع النتيجة بصيغة JSON فقط بدون أي نص إضافي أو علامات markdown، بهذا الشكل الدقيق:\n"
        . '{"summary":"ملخص تقييم عام قصير بالعربية لأداء الطالب","grades":[{"question_id":1,"score":4.5,"feedback":"تعليل قصير بالعربية"}]}'
        . "\nالبيانات:\n" . $promptData;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);

    if ($provider === 'groq') {
        $url = 'https://api.groq.com/openai/v1/chat/completions';
        $payload = json_encode([
            'model' => 'llama-3.3-70b-versatile',
            'temperature' => 0.2,
            'messages' => [
                ['role' => 'system', 'content' => 'You are an accurate Arabic academic exam grader. Output valid JSON only.'],
                ['role' => 'user', 'content' => $instruction]
            ]
        ], JSON_UNESCAPED_UNICODE);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        ]);
    } else {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent';
        $payload = json_encode([
            'contents' => [
                ['parts' => [['text' => $instruction]]]
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'responseMimeType' => 'application/json'
            ]
        ], JSON_UNESCAPED_UNICODE);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey
        ]);
    }

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }

    $decoded = json_decode($response, true);
    $rawText = '';
    if ($provider === 'groq') {
        $rawText = $decoded['choices'][0]['message']['content'] ?? '';
    } else {
        $rawText = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
    }

    $rawText = trim($rawText);
    $rawText = preg_replace('/^```json\s*|\s*```$/i', '', $rawText);
    $result = json_decode($rawText, true);

    if (!is_array($result) || !isset($result['grades']) || !is_array($result['grades'])) {
        return null;
    }
    return $result;
}

function gradeQuizWithAI(PDO $pdo, array $questions, array $studentAnswers): array
{
    $totalScore = 0.0;
    $maxScore = 0;
    $details = [];
    $essayItems = [];
    $questionsById = [];

    foreach ($questions as $q) {
        $qId = (int)$q['question_id'];
        $pts = (int)$q['points'];
        $maxScore += $pts;
        $questionsById[$qId] = $q;
        $ans = trim((string)($studentAnswers[$qId] ?? ''));

        if ($q['question_type'] === 'mcq') {
            $correct = strtoupper(trim((string)$q['correct_option']));
            if (strtoupper($ans) === $correct && $correct !== '') {
                $totalScore += $pts;
                $details[$qId] = ['score' => (float)$pts, 'feedback' => 'إجابة صحيحة.'];
            } else {
                $details[$qId] = ['score' => 0.0, 'feedback' => "إجابة غير صحيحة. الإجابة الصحيحة هي: ($correct)."];
            }
        } else {
            if ($ans === '') {
                $details[$qId] = ['score' => 0.0, 'feedback' => 'لم يتم إدخال إجابة لهذا السؤال.'];
            } else {
                $essayItems[] = [
                    'question_id' => $qId,
                    'question' => $q['question_text'],
                    'model_answer' => $q['model_answer'] ?? '',
                    'student_answer' => $ans,
                    'max_points' => $pts
                ];
            }
        }
    }

    $gradedBy = 'ai';
    $aiSummary = '';

    if (!empty($essayItems)) {
        $settings = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        $provider = $settings['ai_provider'] ?? 'gemini';
        $apiKey = trim($settings['ai_api_key'] ?? '');

        $aiResult = callExternalAI($provider, $apiKey, $essayItems);

        if ($aiResult !== null) {
            $aiSummary = trim((string)($aiResult['summary'] ?? ''));
            $gradedMap = [];
            foreach ($aiResult['grades'] as $g) {
                if (isset($g['question_id'])) {
                    $gradedMap[(int)$g['question_id']] = $g;
                }
            }
            foreach ($essayItems as $item) {
                $qId = $item['question_id'];
                $maxPts = (float)$item['max_points'];
                if (isset($gradedMap[$qId])) {
                    $sc = max(0.0, min($maxPts, round((float)$gradedMap[$qId]['score'] * 2) / 2));
                    $fb = trim((string)($gradedMap[$qId]['feedback'] ?? 'تم التصحيح بواسطة الذكاء الاصطناعي.'));
                    $details[$qId] = ['score' => $sc, 'feedback' => $fb];
                    $totalScore += $sc;
                } else {
                    $local = smartLocalGrade($item['model_answer'], $item['student_answer'], (int)$maxPts);
                    $details[$qId] = $local;
                    $totalScore += $local['score'];
                }
            }
        } else {
            $gradedBy = 'fallback';
            foreach ($essayItems as $item) {
                $local = smartLocalGrade($item['model_answer'], $item['student_answer'], (int)$item['max_points']);
                $details[$item['question_id']] = $local;
                $totalScore += $local['score'];
            }
        }
    }

    if ($aiSummary === '') {
        $pct = $maxScore > 0 ? round(($totalScore / $maxScore) * 100) : 0;
        if ($pct >= 85) {
            $aiSummary = "أداء ممتاز! حصلت على {$pct}% وتظهر فهماً عميقاً لمفاهيم الاختبار.";
        } elseif ($pct >= 60) {
            $aiSummary = "أداء جيد ({$pct}%). راجع ملاحظات الذكاء الاصطناعي لتحسين بعض النقاط.";
        } else {
            $aiSummary = "تحتاج إلى مزيد من المراجعة ({$pct}%). اطلع على تصحيح كل سؤال بالأسفل.";
        }
    }

    return [
        'total_score' => $totalScore,
        'max_score' => $maxScore,
        'graded_by' => $gradedBy,
        'ai_summary' => $aiSummary,
        'details' => $details
    ];
}
