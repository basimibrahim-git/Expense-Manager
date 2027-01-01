<?php
$page_title = "My Calendar";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\Html;
use App\Helpers\Flash;
use App\Helpers\Layout;
use App\Helpers\SubscriptionHelper;

Bootstrap::init();

// Bootstrap contextual colours a reminder may use (free text would be injected into class names)
$allowed_colors = ['primary', 'success', 'danger', 'warning', 'info', 'secondary', 'dark'];

// 2. Handle Actions (Logic BEFORE Header)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    // Permission Check
    if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
        Flash::redirect('calendar.php', 'error', 'Unauthorized: Read-only access');
    }

    $action = $_POST['action'] ?? '';

    if ($action == 'add_reminder') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $date_in = (string) ($_POST['alert_date'] ?? '');
        $d = DateTime::createFromFormat('!Y-m-d', $date_in);
        $recur_type = $_POST['recurrence_type'] ?? 'none';
        if (!in_array($recur_type, ['none', 'monthly', 'yearly'], true)) {
            $recur_type = 'none';
        }
        $color = $_POST['color'] ?? 'primary';
        if (!in_array($color, $allowed_colors, true)) {
            $color = 'primary';
        }

        if ($title === '' || mb_strlen($title) > 255 || !$d || $d->format('Y-m-d') !== $date_in) {
            Flash::redirect('calendar.php', 'error', 'Please enter a title and a valid date.');
        }
        $date = $d->format('Y-m-d 00:00:00'); // alert_date is DATETIME; the calendar form has no time field

        $stmt = $pdo->prepare("INSERT INTO reminders (user_id, tenant_id, title, alert_date, recurrence_type, color) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $_SESSION['tenant_id'], $title, $date, $recur_type, $color]);

        Flash::redirect('calendar.php', 'success', 'Reminder Added');
    } elseif ($action == 'delete_reminder') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if ($id) {
            $stmt = $pdo->prepare("DELETE FROM reminders WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$id, $_SESSION['tenant_id']]);
        }
        Flash::redirect('calendar.php', 'success', 'Reminder deleted');
    }

    header("Location: calendar.php");
    exit;
}

Layout::header();
Layout::sidebar();
echo '<link rel="stylesheet" href="' . BASE_URL . 'assets/css/expenses.css?v=' . (int) @filemtime(__DIR__ . '/assets/css/expenses.css') . '">';

$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');

// Navigation
$prev_month = $month - 1;
$prev_year = $year;
if ($prev_month < 1) {
    $prev_month = 12;
    $prev_year--;
}

$next_month = $month + 1;
$next_year = $year;
if ($next_month > 12) {
    $next_month = 1;
    $next_year++;
}

$month_name = date('F', mktime(0, 0, 0, $month, 10));
$days_in_month = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
$first_day_of_week = date('N', mktime(0, 0, 0, $month, 1, $year)); // 1 (Mon) - 7 (Sun)

// 1. Fetch Events
$events = [];

// A. Subscriptions: one entry per due date in this month (billing cycle counted from the first
//    entry), not one per charge that has been logged. Nothing before the subscription started.
$view_first = sprintf('%04d-%02d-01', $year, $month);
$view_last = sprintf('%04d-%02d-%02d', $year, $month, $days_in_month);
foreach (SubscriptionHelper::load($pdo, (int) $_SESSION['tenant_id'], date('Y-m-d')) as $sub) {
    foreach (SubscriptionHelper::occurrences($sub['anchor'], $sub['cycle'], $view_first, $view_last) as $due) {
        $events[(int) substr($due, 8, 2)][] = [
            'type' => 'sub',
            'title' => $sub['description'],
            'amount' => number_format($sub['amount'], 2),
            'color' => 'warning',
            'icon' => 'fa-repeat'
        ];
    }
}

// Day 29-31 events fall on the month's last day in shorter months instead of disappearing
$viewKey = $year * 12 + $month;

// B. Card Bills
$stmt = $pdo->prepare("SELECT id, card_name, bank_name, bill_day FROM cards WHERE tenant_id = ? AND bill_day IS NOT NULL");
$stmt->execute([$_SESSION['tenant_id']]);
$cards = $stmt->fetchAll();

foreach ($cards as $card) {
    $day = min(max(1, (int) $card['bill_day']), $days_in_month);
    $events[$day][] = [
        'type' => 'bill',
        'title' => $card['bank_name'] . ' Bill',
        'amount' => 'Due',
        'color' => 'danger',
        'icon' => 'fa-file-invoice-dollar'
    ];
}

// C. Custom Reminders
$stmt = $pdo->prepare("SELECT id, title, alert_date, recurrence_type, color FROM reminders WHERE tenant_id = ?");
$stmt->execute([$_SESSION['tenant_id']]);
$reminders = $stmt->fetchAll();

foreach ($reminders as $rem) {
    $rDay = (int) date('j', strtotime($rem['alert_date']));
    $rMonth = (int) date('n', strtotime($rem['alert_date']));
    $rYear = (int) date('Y', strtotime($rem['alert_date']));
    $rKey = $rYear * 12 + $rMonth;

    $recur_type = $rem['recurrence_type'] ?? 'none';

    $should_show = false;
    if ($recur_type == 'monthly') {
        // Show every month on this day, from the start month on (last day of shorter months)
        $should_show = $viewKey >= $rKey;
    } elseif ($recur_type == 'yearly') {
        // Show every year on this month & day (Feb 29 -> Feb 28 in common years), from the start year on
        $should_show = $rMonth == $month && $year >= $rYear;
    } else {
        // One-time: Specific Date
        if ($rMonth == $month && $rYear == $year) {
            $should_show = true;
        }
    }

    if ($should_show) {
        $events[min($rDay, $days_in_month)][] = [
            'type' => 'reminder',
            'id' => $rem['id'],
            'title' => $rem['title'],
            'amount' => '',
            'color' => in_array($rem['color'] ?? '', $allowed_colors, true) ? $rem['color'] : 'primary',
            'icon' => 'fa-bell'
        ];
    }
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h1 class="h3 fw-bold mb-0">My Calendar</h1>
    <div class="d-flex flex-wrap gap-2">
        <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addReminderModal">
                <i class="fa-solid fa-plus me-2"></i> Add Reminder
            </button>
        <?php else: ?>
            <div class="bg-light text-muted px-3 py-1 rounded-pill shadow-sm d-flex align-items-center small">
                <i class="fa-solid fa-lock me-2"></i> Read Only
            </div>
        <?php endif; ?>
        <div class="btn-group">
            <a href="?month=<?php echo htmlspecialchars($prev_month); ?>&year=<?php echo htmlspecialchars($prev_year); ?>"
                class="btn btn-light" aria-label="Previous month"><i class="fa-solid fa-chevron-left"></i></a>
            <span class="btn btn-light fw-bold px-3" style="cursor: default; min-width: 140px;">
                <?php echo htmlspecialchars($month_name . ' ' . $year); ?>
            </span>
            <a href="?month=<?php echo htmlspecialchars($next_month); ?>&year=<?php echo htmlspecialchars($next_year); ?>"
                class="btn btn-light" aria-label="Next month"><i class="fa-solid fa-chevron-right"></i></a>
        </div>
    </div>
</div>

<div class="glass-panel p-4">
    <div class="calendar-wrapper">
    <!-- Days Header -->
    <div style="display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px;min-width:560px;" class="text-center fw-bold text-muted mb-2 d-none d-md-grid">
        <div>Mon</div>
        <div>Tue</div>
        <div>Wed</div>
        <div>Thu</div>
        <div>Fri</div>
        <div>Sat</div>
        <div>Sun</div>
    </div>

    <div class="calendar-grid">
        <?php
        // Empty slots before 1st day
        for ($i = 1; $i < $first_day_of_week; $i++) {
            echo '<div class="calendar-day empty d-none d-md-block"></div>';
        }

        // Days
        for ($d = 1; $d <= $days_in_month; $d++) {
            $is_today = ($d == date('j') && $month == date('n') && $year == date('Y'));
            $day_events = $events[$d] ?? [];

            $bg_class = $is_today ? 'bg-primary-subtle border-primary' : '';

            echo "<div class='calendar-day $bg_class'>";
            echo "<div class='day-number " . ($is_today ? 'text-primary fw-bold' : 'text-muted') . "'>$d</div>";

            echo "<div class='d-flex flex-column gap-1'>";
            foreach ($day_events as $evt) {
                // If it's a reminder, we allow delete
                $is_rem = ($evt['type'] === 'reminder');

                $color = Html::e($evt['color']);
                echo "<div class='event-badge bg-{$color}-subtle text-{$color} small d-flex justify-content-between align-items-center' title='" . Html::e($evt['title']) . "'>";
                echo "<span><i class='fa-solid " . Html::e($evt['icon']) . " me-1'></i>" . Html::e($evt['title']) . "</span>";

                if ($is_rem) {
                    if (($_SESSION['permission'] ?? 'edit') !== 'read_only') {
                        echo "<button type='button' class='btn btn-link p-0 text-danger ms-1' aria-label='" . Html::e('Delete reminder ' . $evt['title']) . "'" .
                            " style='font-size: 0.9em; line-height: 1;'" .
                            " data-onclick='confirmDeleteReminder' data-args='" . Html::args((int) $evt['id'], $evt['title']) . "'>" .
                            " <i class='fa-solid fa-times'></i>" .
                            "</button>";
                    } else {
                        echo "<i class='fa-solid fa-lock text-muted x-small ms-1'></i>";
                    }
                }
                echo "</div>";
            }
            echo "</div>"; // End flex column
        
            echo "</div>";
        }
        ?>
    </div>
    </div><!-- end calendar-wrapper -->
</div>

<style>
    .calendar-wrapper {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .calendar-grid {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 8px;
        min-width: 560px;
    }

    .calendar-day {
        min-height: 100px;
        min-width: 0;
        overflow: hidden;
        background: rgba(255, 255, 255, 0.5);
        border-radius: 10px;
        padding: 8px;
        border: 1px solid rgba(255, 255, 255, 0.2);
    }

    .calendar-day.empty {
        background: none;
        border: none;
    }

    .day-number {
        font-size: 1em;
        margin-bottom: 4px;
    }

    .event-badge {
        font-size: 0.72em;
        padding: 2px 5px;
        border-radius: 4px;
        margin-bottom: 2px;
        min-width: 0;
        overflow: hidden;
    }

    .event-badge span {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        min-width: 0;
        flex: 1;
    }

    @media (max-width: 768px) {
        .calendar-grid {
            display: flex;
            flex-direction: column;
            min-width: unset;
        }

        .calendar-day {
            min-height: auto;
        }

        .calendar-day.empty {
            display: none;
        }
    }
</style>

<!-- Add Reminder Modal -->
<div class="modal fade" id="addReminderModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-panel border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold">Add New Reminder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" value="add_reminder">

                    <div class="mb-3">
                        <label for="reminder_title" class="form-label">Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" id="reminder_title" class="form-control"
                            placeholder="e.g. Passport Expiry" required>
                    </div>

                    <div class="mb-3">
                        <label for="alert_date" class="form-label">Date <span class="text-danger">*</span></label>
                        <input type="date" name="alert_date" id="alert_date" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label for="recurrence_type" class="form-label">Recurrence</label>
                        <select name="recurrence_type" id="recurrence_type" class="form-select">
                            <option value="none">One-time (No Repeat)</option>
                            <option value="monthly">Monthly (Every Month on this day)</option>
                            <option value="yearly">Yearly (Every Year on this date)</option>
                        </select>
                        <div class="form-text small">Great for subscriptions, birthdays, or annual fees.</div>
                    </div>

                    <fieldset class="mb-4">
                        <legend class="form-label fs-6">Color Tag</legend>
                        <div class="d-flex gap-2">
                            <input type="radio" class="btn-check" name="color" id="c_primary" value="primary" checked>
                            <label class="btn btn-outline-primary btn-sm rounded-pill" for="c_primary">Blue</label>

                            <input type="radio" class="btn-check" name="color" id="c_danger" value="danger">
                            <label class="btn btn-outline-danger btn-sm rounded-pill" for="c_danger">Red</label>

                            <input type="radio" class="btn-check" name="color" id="c_success" value="success">
                            <label class="btn btn-outline-success btn-sm rounded-pill" for="c_success">Green</label>

                            <input type="radio" class="btn-check" name="color" id="c_warning" value="warning">
                            <label class="btn btn-outline-warning btn-sm rounded-pill" for="c_warning">Yellow</label>
                        </div>
                    </fieldset>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary fw-bold">Save Reminder</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteReminderModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content glass-panel border-0">
            <div class="modal-body text-center py-4">
                <i class="fa-solid fa-trash-can text-danger fa-3x mb-3"></i>
                <h5 class="fw-bold">Delete Reminder?</h5>
                <p id="deleteReminderMsg" class="text-muted small">This cannot be undone.</p>

                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" value="delete_reminder">
                    <input type="hidden" name="id" id="deleteReminderId">

                    <div class="d-flex justify-content-center gap-2 mt-3">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    function confirmDeleteReminder(id, title) {
        document.getElementById('deleteReminderId').value = id;
        const msg = document.getElementById('deleteReminderMsg');
        msg.textContent = 'Delete reminder: ';
        const strong = document.createElement('strong');
        strong.textContent = title;
        msg.appendChild(strong);
        msg.appendChild(document.createTextNode('?'));
        msg.appendChild(document.createElement('br'));
        const warn = document.createElement('span');
        warn.className = 'text-danger small';
        warn.textContent = 'This cannot be undone.';
        msg.appendChild(warn);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteReminderModal')).show();
    }
</script>

<?php Layout::footer(); ?>
