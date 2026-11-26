<?php
require_once '../config/auth_check.php';
requireRole('instructor');
require_once '../config/db.php';

$instructorId = $_SESSION['instructor_id'] ?? 0;

$myCoursesStmt = $pdo->prepare("SELECT course_id, course_code, course_name FROM courses WHERE instructor_id = ? ORDER BY course_id DESC");
$myCoursesStmt->execute([$instructorId]);
$myCourses = $myCoursesStmt->fetchAll();

if (empty($myCourses)) {
    header("Location: dashboard.php");
    exit;
}

$courseId = (int)($_GET['course_id'] ?? $myCourses[0]['course_id']);
$cStmt = $pdo->prepare("SELECT * FROM courses WHERE course_id = ? AND instructor_id = ?");
$cStmt->execute([$courseId, $instructorId]);
$course = $cStmt->fetch();
if (!$course) {
    header("Location: dashboard.php");
    exit;
}

$success = $_GET['msg'] ?? '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_quiz') {
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $dueRaw = trim($_POST['due_date'] ?? '');
        $dueDate = $dueRaw !== '' ? str_replace('T', ' ', $dueRaw) : null;

        if ($title === '') {
            $error = 'يرجى إدخال عنوان الاختبار.';
        } else {
            $stmt = $pdo->prepare("INSERT INTO quizzes (course_id, instructor_id, title, description, due_date, total_score, is_published) VALUES (?, ?, ?, ?, ?, 0, 0)");
            $stmt->execute([$courseId, $instructorId, $title, $desc, $dueDate]);
            $newQuizId = (int)$pdo->lastInsertId();
            header("Location: quizzes.php?course_id=$courseId&quiz_id=$newQuizId&msg=" . urlencode('تم إنشاء الاختبار! أضف الأسئلة الآن ثم اضغط نشر وإرسال للطلبة.'));
            exit;
        }
    } elseif ($action === 'add_question') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $qType = ($_POST['question_type'] ?? 'essay') === 'mcq' ? 'mcq' : 'essay';
        $qText = trim($_POST['question_text'] ?? '');
        $points = max(1, (int)($_POST['points'] ?? 5));

        $qOwn = $pdo->prepare("SELECT quiz_id FROM quizzes WHERE quiz_id = ? AND course_id = ? AND instructor_id = ?");
        $qOwn->execute([$quizId, $courseId, $instructorId]);
        if (!$qOwn->fetchColumn()) {
            $error = 'الاختبار غير موجود.';
        } elseif ($qText === '') {
            $error = 'يرجى كتابة نص السؤال.';
        } else {
            if ($qType === 'mcq') {
                $optA = trim($_POST['option_a'] ?? '');
                $optB = trim($_POST['option_b'] ?? '');
                $optC = trim($_POST['option_c'] ?? '');
                $optD = trim($_POST['option_d'] ?? '');
                $correct = strtoupper(trim($_POST['correct_option'] ?? 'A'));
                if ($optA === '' || $optB === '') {
                    $error = 'يرجى إدخال الخيارين (أ) و (ب) على الأقل.';
                } else {
                    $ins = $pdo->prepare("INSERT INTO quiz_questions (quiz_id, question_type, question_text, option_a, option_b, option_c, option_d, correct_option, points) VALUES (?, 'mcq', ?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([$quizId, $qText, $optA, $optB, $optC, $optD, $correct, $points]);
                }
            } else {
                $modelAns = trim($_POST['model_answer'] ?? '');
                if ($modelAns === '') {
                    $error = 'يرجى كتابة الإجابة النموذجية ليعتمد عليها الذكاء الاصطناعي في التصحيح.';
                } else {
                    $ins = $pdo->prepare("INSERT INTO quiz_questions (quiz_id, question_type, question_text, model_answer, points) VALUES (?, 'essay', ?, ?, ?)");
                    $ins->execute([$quizId, $qText, $modelAns, $points]);
                }
            }

            if ($error === '') {
                $pdo->prepare("UPDATE quizzes SET total_score = (SELECT COALESCE(SUM(points), 0) FROM quiz_questions WHERE quiz_id = ?) WHERE quiz_id = ?")
                    ->execute([$quizId, $quizId]);
                header("Location: quizzes.php?course_id=$courseId&quiz_id=$quizId&msg=" . urlencode('تم إضافة السؤال وتحديث الدرجة الكلية.'));
                exit;
            }
        }
    } elseif ($action === 'delete_question') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $questionId = (int)($_POST['question_id'] ?? 0);
        $pdo->prepare("DELETE q FROM quiz_questions q JOIN quizzes z ON q.quiz_id = z.quiz_id WHERE q.question_id = ? AND z.quiz_id = ? AND z.instructor_id = ?")
            ->execute([$questionId, $quizId, $instructorId]);
        $pdo->prepare("UPDATE quizzes SET total_score = (SELECT COALESCE(SUM(points), 0) FROM quiz_questions WHERE quiz_id = ?) WHERE quiz_id = ?")
            ->execute([$quizId, $quizId]);
        header("Location: quizzes.php?course_id=$courseId&quiz_id=$quizId&msg=" . urlencode('تم حذف السؤال.'));
        exit;
    } elseif ($action === 'publish_quiz') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $qCheck = $pdo->prepare("SELECT title, (SELECT COUNT(*) FROM quiz_questions WHERE quiz_id = quizzes.quiz_id) AS q_count FROM quizzes WHERE quiz_id = ? AND course_id = ? AND instructor_id = ?");
        $qCheck->execute([$quizId, $courseId, $instructorId]);
        $qData = $qCheck->fetch();

        if (!$qData || (int)$qData['q_count'] === 0) {
            $error = 'أضف سؤالاً واحداً على الأقل قبل نشر الاختبار للطلبة.';
        } else {
            $pdo->prepare("UPDATE quizzes SET is_published = 1 WHERE quiz_id = ?")->execute([$quizId]);

            $studStmt = $pdo->prepare("SELECT s.user_id FROM enrollments e JOIN students s ON e.student_id = s.student_id WHERE e.course_id = ?");
            $studStmt->execute([$courseId]);
            $studentsUsers = $studStmt->fetchAll();

            $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            foreach ($studentsUsers as $st) {
                $nStmt->execute([$st['user_id'], "اختبار جديد في ({$course['course_name']}): {$qData['title']} — متاح الآن للإجابة والتصحيح بالذكاء الاصطناعي."]);
            }
            header("Location: quizzes.php?course_id=$courseId&quiz_id=$quizId&msg=" . urlencode('تم نشر الاختبار وإشعار جميع طلاب المقرر (' . count($studentsUsers) . ' طالب)!'));
            exit;
        }
    } elseif ($action === 'delete_quiz') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $pdo->prepare("DELETE FROM quizzes WHERE quiz_id = ? AND course_id = ? AND instructor_id = ?")->execute([$quizId, $courseId, $instructorId]);
        header("Location: quizzes.php?course_id=$courseId&msg=" . urlencode('تم حذف الاختبار.'));
        exit;
    }
}

$quizzesStmt = $pdo->prepare("
    SELECT q.*,
           (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.quiz_id) AS questions_count,
           (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id = q.quiz_id) AS attempts_count
    FROM quizzes q
    WHERE q.course_id = ? AND q.instructor_id = ?
    ORDER BY q.quiz_id DESC
");
$quizzesStmt->execute([$courseId, $instructorId]);
$quizzes = $quizzesStmt->fetchAll();

$selectedQuizId = (int)($_GET['quiz_id'] ?? 0);
$tab = $_GET['tab'] ?? 'questions';
$selectedQuiz = null;
$questions = [];
$attempts = [];
$answersByAttempt = [];

if ($selectedQuizId > 0) {
    $sqStmt = $pdo->prepare("SELECT * FROM quizzes WHERE quiz_id = ? AND course_id = ? AND instructor_id = ?");
    $sqStmt->execute([$selectedQuizId, $courseId, $instructorId]);
    $selectedQuiz = $sqStmt->fetch();

    if ($selectedQuiz) {
        $qqStmt = $pdo->prepare("SELECT * FROM quiz_questions WHERE quiz_id = ? ORDER BY question_id ASC");
        $qqStmt->execute([$selectedQuizId]);
        $questions = $qqStmt->fetchAll();

        $atStmt = $pdo->prepare("
            SELECT qa.*, st.student_number, u.full_name
            FROM quiz_attempts qa
            JOIN students st ON qa.student_id = st.student_id
            JOIN users u ON st.user_id = u.user_id
            WHERE qa.quiz_id = ?
            ORDER BY qa.total_score DESC, qa.submitted_at DESC
        ");
        $atStmt->execute([$selectedQuizId]);
        $attempts = $atStmt->fetchAll();

        if (!empty($attempts)) {
            $ansStmt = $pdo->prepare("
                SELECT qans.*, qq.question_text, qq.points
                FROM quiz_answers qans
                JOIN quiz_questions qq ON qans.question_id = qq.question_id
                JOIN quiz_attempts qa ON qans.attempt_id = qa.attempt_id
                WHERE qa.quiz_id = ?
                ORDER BY qans.question_id ASC
            ");
            $ansStmt->execute([$selectedQuizId]);
            foreach ($ansStmt->fetchAll() as $row) {
                $answersByAttempt[(int)$row['attempt_id']][] = $row;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الاختبارات (AI) - <?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">الاختبارات والتصحيح بالذكاء الاصطناعي</h5>
        <div class="d-flex gap-2">
            <a href="course.php?id=<?= $courseId ?>" class="btn btn-outline-light btn-sm">إدارة المقرر</a>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">لوحة الأستاذ</a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- اختيار المقرر وزر إنشاء اختبار -->
    <div class="card card-box p-3 mb-4">
        <div class="row g-2 align-items-end">
            <div class="col-md-8">
                <form method="GET">
                    <label class="form-label small fw-bold">المقرر الدراسي</label>
                    <select name="course_id" class="form-select" onchange="this.form.submit()">
                        <?php foreach ($myCourses as $mc): ?>
                            <option value="<?= (int)$mc['course_id'] ?>" <?= (int)$mc['course_id'] === $courseId ? 'selected' : '' ?>>
                                <?= htmlspecialchars($mc['course_code'] . ' - ' . $mc['course_name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <div class="col-md-4 text-md-end">
                <button class="btn btn-platform w-100" data-bs-toggle="modal" data-bs-target="#newQuizModal">+ إنشاء اختبار جديد</button>
            </div>
        </div>
    </div>

    <!-- جدول الاختبارات -->
    <div class="card card-box p-3 mb-4">
        <h6 class="fw-bold mb-3">اختبارات المقرر (<?= count($quizzes) ?>)</h6>
        <?php if (empty($quizzes)): ?>
            <p class="text-muted mb-0">لم تنشئ أي اختبار لهذا المقرر بعد. اضغط على "+ إنشاء اختبار جديد".</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr><th>العنوان</th><th>الأسئلة</th><th>الدرجة الكلية</th><th>الحالة</th><th>المختبرون</th><th>إجراءات</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($quizzes as $q): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($q['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int)$q['questions_count'] ?></td>
                                <td><?= (int)$q['total_score'] ?></td>
                                <td>
                                    <?php if ((int)$q['is_published'] === 1): ?>
                                        <span class="badge bg-success">منشور لكل الطلبة</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">مسودة</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-primary"><?= (int)$q['attempts_count'] ?></span></td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <a href="?course_id=<?= $courseId ?>&quiz_id=<?= (int)$q['quiz_id'] ?>&tab=questions" class="btn btn-sm btn-outline-primary">الأسئلة</a>
                                        <a href="?course_id=<?= $courseId ?>&quiz_id=<?= (int)$q['quiz_id'] ?>&tab=results" class="btn btn-sm btn-success">النتائج (AI)</a>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('حذف هذا الاختبار بالكامل؟');">
                                            <input type="hidden" name="action" value="delete_quiz">
                                            <input type="hidden" name="quiz_id" value="<?= (int)$q['quiz_id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">حذف</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- تفاصيل الاختبار المختار -->
    <?php if ($selectedQuiz): ?>
        <div class="card card-box p-4 border border-primary">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2 border-bottom pb-3">
                <div>
                    <h5 class="fw-bold text-primary mb-1"><?= htmlspecialchars($selectedQuiz['title'], ENT_QUOTES, 'UTF-8') ?></h5>
                    <span class="small text-muted">الدرجة الكلية: <strong><?= (int)$selectedQuiz['total_score'] ?></strong> | عدد الأسئلة: <strong><?= count($questions) ?></strong></span>
                </div>
                <div class="d-flex gap-2">
                    <?php if ((int)$selectedQuiz['is_published'] === 0): ?>
                        <form method="POST">
                            <input type="hidden" name="action" value="publish_quiz">
                            <input type="hidden" name="quiz_id" value="<?= $selectedQuizId ?>">
                            <button type="submit" class="btn btn-success fw-bold">🚀 نشر الاختبار وإرساله للطلبة</button>
                        </form>
                    <?php else: ?>
                        <span class="badge bg-success align-self-center p-2">✅ منشور ومتاح للطلبة</span>
                    <?php endif; ?>
                </div>
            </div>

            <ul class="nav nav-tabs mb-4">
                <li class="nav-item">
                    <a class="nav-link <?= $tab === 'questions' ? 'active fw-bold' : '' ?>" href="?course_id=<?= $courseId ?>&quiz_id=<?= $selectedQuizId ?>&tab=questions">الأسئلة (<?= count($questions) ?>)</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $tab === 'results' ? 'active fw-bold' : '' ?>" href="?course_id=<?= $courseId ?>&quiz_id=<?= $selectedQuizId ?>&tab=results">نتائج تصحيح الذكاء الاصطناعي (<?= count($attempts) ?>)</a>
                </li>
            </ul>

            <?php if ($tab === 'questions'): ?>
                <!-- إضافة سؤال جديد -->
                <div class="bg-light p-3 rounded mb-4">
                    <h6 class="fw-bold mb-3">+ إضافة سؤال جديد للاختبار</h6>
                    <form method="POST">
                        <input type="hidden" name="action" value="add_question">
                        <input type="hidden" name="quiz_id" value="<?= $selectedQuizId ?>">
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">نوع السؤال</label>
                                <select name="question_type" id="qTypeSelect" class="form-select" onchange="toggleQuestionType()">
                                    <option value="essay">سؤال مقالي / تعريفي (يصححه الذكاء الاصطناعي)</option>
                                    <option value="mcq">اختيار من متعدد (MCQ)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">درجة السؤال</label>
                                <input type="number" name="points" class="form-control" value="5" min="1" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold">نص السؤال</label>
                            <textarea name="question_text" class="form-control" rows="2" placeholder="اكتب السؤال هنا..." required></textarea>
                        </div>

                        <div id="essayBox" class="mb-3">
                            <label class="form-label small fw-semibold text-primary">الإجابة النموذجية (يعتمد عليها الذكاء الاصطناعي في التصحيح)</label>
                            <textarea name="model_answer" class="form-control" rows="2" placeholder="اكتب الإجابة الصحيحة والنقاط الأساسية المطلوبة..."></textarea>
                        </div>

                        <div id="mcqBox" class="d-none mb-3">
                            <div class="row g-2 mb-2">
                                <div class="col-md-6"><input type="text" name="option_a" class="form-control form-control-sm" placeholder="الخيار (أ) - A"></div>
                                <div class="col-md-6"><input type="text" name="option_b" class="form-control form-control-sm" placeholder="الخيار (ب) - B"></div>
                                <div class="col-md-6"><input type="text" name="option_c" class="form-control form-control-sm" placeholder="الخيار (ج) - C (اختياري)"></div>
                                <div class="col-md-6"><input type="text" name="option_d" class="form-control form-control-sm" placeholder="الخيار (د) - D (اختياري)"></div>
                            </div>
                            <label class="form-label small fw-semibold">الحرف الصحيح</label>
                            <select name="correct_option" class="form-select form-select-sm w-auto">
                                <option value="A">A</option><option value="B">B</option><option value="C">C</option><option value="D">D</option>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-platform btn-sm fw-bold">+ حفظ السؤال</button>
                    </form>
                </div>

                <!-- قائمة الأسئلة المضافة -->
                <?php if (empty($questions)): ?>
                    <p class="text-muted">لا توجد أسئلة مضافة بعد.</p>
                <?php else: ?>
                    <?php foreach ($questions as $idx => $qq): ?>
                        <div class="border rounded p-3 mb-2 bg-white">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <span class="badge <?= $qq['question_type'] === 'mcq' ? 'bg-info text-dark' : 'bg-primary' ?> mb-1">
                                        <?= $qq['question_type'] === 'mcq' ? 'اختيار من متعدد' : 'مقالي (AI)' ?> - <?= (int)$qq['points'] ?> درجات
                                    </span>
                                    <p class="fw-bold mb-1"><?= ($idx + 1) . '. ' . htmlspecialchars($qq['question_text'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php if ($qq['question_type'] === 'essay'): ?>
                                        <p class="small text-success mb-0"><strong>الإجابة النموذجية:</strong> <?= htmlspecialchars($qq['model_answer'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php else: ?>
                                        <p class="small text-muted mb-0">
                                            A: <?= htmlspecialchars($qq['option_a'], ENT_QUOTES, 'UTF-8') ?> |
                                            B: <?= htmlspecialchars($qq['option_b'], ENT_QUOTES, 'UTF-8') ?>
                                            <?= $qq['option_c'] ? ' | C: ' . htmlspecialchars($qq['option_c'], ENT_QUOTES, 'UTF-8') : '' ?>
                                            <?= $qq['option_d'] ? ' | D: ' . htmlspecialchars($qq['option_d'], ENT_QUOTES, 'UTF-8') : '' ?>
                                            <strong class="text-success ms-2">(الصحيح: <?= htmlspecialchars($qq['correct_option'], ENT_QUOTES, 'UTF-8') ?>)</strong>
                                        </p>
                                    <?php endif; ?>
                                </div>
                                <form method="POST" onsubmit="return confirm('حذف السؤال؟');">
                                    <input type="hidden" name="action" value="delete_question">
                                    <input type="hidden" name="quiz_id" value="<?= $selectedQuizId ?>">
                                    <input type="hidden" name="question_id" value="<?= (int)$qq['question_id'] ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm">حذف</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

            <?php else: ?>
                <!-- تبويب النتائج -->
                <?php if (empty($attempts)): ?>
                    <div class="alert alert-info mb-0">لم يقم أي طالب بحل هذا الاختبار بعد.</div>
                <?php else: ?>
                    <?php foreach ($attempts as $att): ?>
                        <div class="border rounded p-3 mb-3 bg-white">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                                <div>
                                    <strong class="fs-6"><?= htmlspecialchars($att['full_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span class="text-muted small ms-2">(<?= htmlspecialchars($att['student_number'], ENT_QUOTES, 'UTF-8') ?>)</span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-secondary"><?= $att['graded_by'] === 'ai' ? '🤖 AI خارجي' : '🧠 محرك التصحيح الذكي' ?></span>
                                    <span class="badge bg-success fs-6">النتيجة: <?= (float)$att['total_score'] ?> / <?= (int)$att['max_score'] ?></span>
                                </div>
                            </div>
                            <p class="small text-primary mb-2"><strong>تقييم الذكاء الاصطناعي:</strong> <?= htmlspecialchars($att['ai_summary'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered mb-0 small">
                                    <thead class="table-light">
                                        <tr><th>السؤال</th><th>إجابة الطالب</th><th>الدرجة</th><th>تعليل الذكاء الاصطناعي</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (($answersByAttempt[(int)$att['attempt_id']] ?? []) as $ans): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($ans['question_text'], ENT_QUOTES, 'UTF-8') ?></td>
                                                <td><?= htmlspecialchars($ans['student_answer'], ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="fw-bold"><?= (float)$ans['awarded_score'] ?> / <?= (int)$ans['points'] ?></td>
                                                <td class="text-muted"><?= htmlspecialchars($ans['ai_feedback'], ENT_QUOTES, 'UTF-8') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Modal إنشاء اختبار جديد -->
<div class="modal fade" id="newQuizModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="create_quiz">
            <div class="modal-header">
                <h5 class="modal-title">إنشاء اختبار إلكتروني (AI)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">عنوان الاختبار</label>
                    <input type="text" name="title" class="form-control" placeholder="الاختبار القصير الأول" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">تعليمات الاختبار</label>
                    <textarea name="description" class="form-control" rows="2" placeholder="أجب بوضوح، سيتم التصحيح تلقائياً بالذكاء الاصطناعي..."></textarea>
                </div>
                <div class="mb-2">
                    <label class="form-label">آخر موعد للتقديم (اختياري)</label>
                    <input type="datetime-local" name="due_date" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">إنشاء وإضافة الأسئلة</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function toggleQuestionType() {
    const type = document.getElementById('qTypeSelect').value;
    document.getElementById('essayBox').classList.toggle('d-none', type === 'mcq');
    document.getElementById('mcqBox').classList.toggle('d-none', type !== 'mcq');
}
</script>
</body>
</html>
