<?php
require_once '../config/auth_check.php';
requireRole('student');
require_once '../config/db.php';
require_once '../config/ai_grader.php';

$studentId = $_SESSION['student_id'] ?? 0;
$userId = $_SESSION['user_id'];
$quizId = (int)($_GET['id'] ?? 0);

$qStmt = $pdo->prepare("
    SELECT q.*, c.course_name, c.course_code, c.instructor_id,
           (q.due_date IS NOT NULL AND NOW() > q.due_date) AS is_expired
    FROM quizzes q
    JOIN courses c ON q.course_id = c.course_id
    JOIN enrollments e ON e.course_id = c.course_id AND e.student_id = ?
    WHERE q.quiz_id = ? AND q.is_published = 1
");
$qStmt->execute([$studentId, $quizId]);
$quiz = $qStmt->fetch();

if (!$quiz) {
    header("Location: dashboard.php");
    exit;
}

$attStmt = $pdo->prepare("SELECT * FROM quiz_attempts WHERE quiz_id = ? AND student_id = ? LIMIT 1");
$attStmt->execute([$quizId, $studentId]);
$existingAttempt = $attStmt->fetch();

$qqStmt = $pdo->prepare("SELECT * FROM quiz_questions WHERE quiz_id = ? ORDER BY question_id ASC");
$qqStmt->execute([$quizId]);
$questions = $qqStmt->fetchAll();

$error = '';
$justGraded = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$existingAttempt) {
    if ((int)$quiz['is_expired'] === 1) {
        $error = 'انتهى الوقت المحدد لتقديم هذا الاختبار.';
    } elseif (empty($questions)) {
        $error = 'لا توجد أسئلة في هذا الاختبار.';
    } else {
        $studentAnswers = $_POST['answers'] ?? [];
        $result = gradeQuizWithAI($pdo, $questions, $studentAnswers);

        try {
            $pdo->beginTransaction();

            $insAtt = $pdo->prepare("
                INSERT INTO quiz_attempts (quiz_id, student_id, total_score, max_score, ai_summary, graded_by)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $insAtt->execute([
                $quizId,
                $studentId,
                $result['total_score'],
                $result['max_score'],
                $result['ai_summary'],
                $result['graded_by']
            ]);
            $attemptId = (int)$pdo->lastInsertId();

            $insAns = $pdo->prepare("
                INSERT INTO quiz_answers (attempt_id, question_id, student_answer, awarded_score, ai_feedback)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($questions as $q) {
                $qId = (int)$q['question_id'];
                $ansText = trim((string)($studentAnswers[$qId] ?? ''));
                $detail = $result['details'][$qId] ?? ['score' => 0, 'feedback' => ''];
                $insAns->execute([$attemptId, $qId, $ansText, $detail['score'], $detail['feedback']]);
            }

            // إشعار الطالب بالنتيجة
            $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
                ->execute([$userId, "نتيجة اختبار ({$quiz['title']}) في {$quiz['course_name']}: {$result['total_score']} / {$result['max_score']}"]);

            // إشعار الأستاذ بإكمال الطالب للاختبار
            $instUserStmt = $pdo->prepare("SELECT user_id FROM instructors WHERE instructor_id = ?");
            $instUserStmt->execute([$quiz['instructor_id']]);
            $instUserId = $instUserStmt->fetchColumn();
            if ($instUserId) {
                $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
                    ->execute([$instUserId, "أكمل الطالب ({$_SESSION['full_name']}) اختبار ({$quiz['title']}) وحصل على {$result['total_score']} / {$result['max_score']}."]);
            }

            $pdo->commit();
            $justGraded = true;

            $attStmt->execute([$quizId, $studentId]);
            $existingAttempt = $attStmt->fetch();
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'حدث خطأ أثناء حفظ نتيجة الاختبار.';
        }
    }
}

$gradedAnswers = [];
if ($existingAttempt) {
    $gaStmt = $pdo->prepare("
        SELECT qans.*, qq.question_text, qq.question_type, qq.points, qq.model_answer, qq.correct_option
        FROM quiz_answers qans
        JOIN quiz_questions qq ON qans.question_id = qq.question_id
        WHERE qans.attempt_id = ?
        ORDER BY qq.question_id ASC
    ");
    $gaStmt->execute([$existingAttempt['attempt_id']]);
    $gradedAnswers = $gaStmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8') ?> - اختبار ذكي</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); max-width: 780px; margin: auto; }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
        .score-hero { background: linear-gradient(135deg, #1e8449, #27ae60); color: #fff; border-radius: 10px; padding: 24px; text-align: center; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">اختبار: <?= htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8') ?></h5>
        <a href="course.php?id=<?= (int)$quiz['course_id'] ?>" class="btn btn-outline-light btn-sm">العودة للمقرر</a>
    </div>
</nav>

<div class="container pb-5">
    <div class="card card-box p-4">
        <div class="mb-3 border-bottom pb-3">
            <h4 class="fw-bold mb-1"><?= htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8') ?></h4>
            <p class="text-muted small mb-1">المقرر: <?= htmlspecialchars($quiz['course_name'] . ' (' . $quiz['course_code'] . ')', ENT_QUOTES, 'UTF-8') ?> | الدرجة الكلية: <strong><?= (int)$quiz['total_score'] ?></strong></p>
            <?php if (!empty($quiz['description'])): ?>
                <p class="small mb-0"><?= nl2br(htmlspecialchars($quiz['description'], ENT_QUOTES, 'UTF-8')) ?></p>
            <?php endif; ?>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($existingAttempt): ?>
            <?php
            $max = (int)$existingAttempt['max_score'];
            $earned = (float)$existingAttempt['total_score'];
            $pct = $max > 0 ? round(($earned / $max) * 100) : 0;
            ?>
            <div class="score-hero mb-4">
                <div class="small mb-1"><?= $justGraded ? '🤖 تم التصحيح الفوري بالذكاء الاصطناعي!' : 'نتيجة الاختبار المعتمدة' ?></div>
                <h1 class="display-5 fw-bold mb-1"><?= $earned ?> / <?= $max ?></h1>
                <div class="fs-5 mb-2">النسبة المئوية: <strong><?= $pct ?>%</strong></div>
                <span class="badge bg-light text-dark">
                    <?= $existingAttempt['graded_by'] === 'ai' ? 'تم التصحيح عبر الذكاء الاصطناعي الخارجي' : 'تم التصحيح عبر محرك الذكاء الاصطناعي الداخلي' ?>
                </span>
            </div>

            <div class="alert alert-info mb-4">
                <strong>🤖 تقييم الذكاء الاصطناعي العام:</strong><br>
                <?= htmlspecialchars($existingAttempt['ai_summary'] ?? '', ENT_QUOTES, 'UTF-8') ?>
            </div>

            <h5 class="fw-bold mb-3">تفاصيل التصحيح لكل سؤال</h5>
            <?php foreach ($gradedAnswers as $idx => $ga): ?>
                <div class="border rounded p-3 mb-3 bg-light">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold"><?= ($idx + 1) . '. ' . htmlspecialchars($ga['question_text'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="badge <?= (float)$ga['awarded_score'] >= (int)$ga['points'] * 0.5 ? 'bg-success' : 'bg-danger' ?>">
                            <?= (float)$ga['awarded_score'] ?> / <?= (int)$ga['points'] ?>
                        </span>
                    </div>
                    <p class="small mb-1"><strong>إجابتك:</strong> <?= htmlspecialchars($ga['student_answer'] ?: '(بدون إجابة)', ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="small text-primary mb-0"><strong>ملاحظة المصحح الذكي:</strong> <?= htmlspecialchars($ga['ai_feedback'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endforeach; ?>

        <?php elseif ((int)$quiz['is_expired'] === 1): ?>
            <div class="alert alert-warning mb-0">عذراً، انتهى الموعد النهائي لتقديم هذا الاختبار.</div>

        <?php else: ?>
            <form method="POST" onsubmit="const b=document.getElementById('submitQuizBtn'); b.disabled=true; b.innerText='جاري التصحيح بالذكاء الاصطناعي...';">
                <?php foreach ($questions as $idx => $q): ?>
                    <?php $qId = (int)$q['question_id']; ?>
                    <div class="border rounded p-3 mb-3 bg-light">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="fw-bold"><?= ($idx + 1) . '. ' . htmlspecialchars($q['question_text'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="badge bg-secondary"><?= (int)$q['points'] ?> درجات</span>
                        </div>

                        <?php if ($q['question_type'] === 'mcq'): ?>
                            <?php
                            $opts = ['A' => $q['option_a'], 'B' => $q['option_b'], 'C' => $q['option_c'], 'D' => $q['option_d']];
                            foreach ($opts as $letter => $optText):
                                if (trim((string)$optText) === '') continue;
                            ?>
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="radio" name="answers[<?= $qId ?>]" id="q_<?= $qId ?>_<?= $letter ?>" value="<?= $letter ?>" required>
                                    <label class="form-check-label" for="q_<?= $qId ?>_<?= $letter ?>">
                                        <strong><?= $letter ?>)</strong> <?= htmlspecialchars($optText, ENT_QUOTES, 'UTF-8') ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <textarea name="answers[<?= $qId ?>]" class="form-control" rows="3" placeholder="اكتب إجابتك هنا بوضوح ليتم تصحيحها بالذكاء الاصطناعي..." required></textarea>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <button type="submit" id="submitQuizBtn" class="btn btn-success w-100 py-2 fw-bold fs-6">
                    🤖 تسليم الاختبار وإبراز النتيجة بالذكاء الاصطناعي
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
