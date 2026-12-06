<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_cbt\application\usecase;

defined('MOODLE_INTERNAL') || die();

/**
 * Use case to manage exam schedules from frontend (Next.js) into Moodle mod_cbt
 * and mirror standard Moodle Quiz (mod_quiz) activities into mod_cbt so every
 * Moodle exam is visible and synchronized bidirectionally in Aksaventra CBT.
 *
 * @package    mod_cbt
 * @copyright  2026 Aksaventra
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manage_exam_schedule {

    /** @var string[] Errors captured during the most recent quiz mirror sync */
    private $last_sync_errors = [];

    /**
     * Return any non-fatal errors encountered during the last quiz mirror sync.
     *
     * @return string[]
     */
    public function get_last_sync_errors(): array {
        return $this->last_sync_errors;
    }

    /**
     * Multi-byte safe substring truncation without requiring mbstring extension.
     */
    private static function safe_substr(string $text, int $maxLength): string {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $maxLength);
        }
        return substr($text, 0, $maxLength);
    }

    /**
     * Batch-fetch enrolled student user IDs per Moodle course (mdl_enrol + mdl_user_enrolments),
     * excluding site admins and users holding staff roles (manager, coursecreator, editingteacher, teacher).
     *
     * @param int[] $courseIds
     * @return array<int, int[]> Map of course_id => sorted student user_ids
     */
    public function get_course_enrolled_student_ids_map(array $courseIds = []): array {
        global $DB, $CFG;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('enrol') || !$dbman->table_exists('user_enrolments')) {
            return [];
        }

        $cleanCourseIds = array_values(array_unique(array_filter(array_map('intval', $courseIds), fn($id) => $id > 1)));
        if (!empty($courseIds) && empty($cleanCourseIds)) {
            return [];
        }

        $siteAdminIds = [];
        foreach (explode(',', (string)($CFG->siteadmins ?? '')) as $rawAdminId) {
            $aid = (int)trim($rawAdminId);
            if ($aid > 0) {
                $siteAdminIds[$aid] = true;
            }
        }

        // Identify global staff (system/category managers, coursecreators, editingteachers, teachers)
        // and per-course staff so teachers enrolled in a course are never added as student test-takers.
        $globalStaffIds = $siteAdminIds;
        $courseStaffIds = [];
        try {
            $roleSql = "SELECT ra.id, ra.userid, r.shortname, r.archetype, ctx.contextlevel, ctx.instanceid
                          FROM {role_assignments} ra
                          JOIN {role} r ON r.id = ra.roleid
                          JOIN {context} ctx ON ctx.id = ra.contextid";
            $roleRows = $DB->get_records_sql($roleSql);
            foreach ($roleRows as $rr) {
                $uid = (int)$rr->userid;
                $short = strtolower(trim((string)($rr->shortname ?? '')));
                $arch = strtolower(trim((string)($rr->archetype ?? '')));
                $isStaffRole = in_array($short, ['manager', 'coursecreator', 'editingteacher', 'teacher'], true)
                    || in_array($arch, ['manager', 'coursecreator', 'editingteacher', 'teacher'], true);
                if (!$isStaffRole) {
                    continue;
                }
                $ctxLevel = (int)$rr->contextlevel;
                if ($ctxLevel === CONTEXT_SYSTEM || $ctxLevel === CONTEXT_COURSECAT) {
                    $globalStaffIds[$uid] = true;
                } else if ($ctxLevel === CONTEXT_COURSE) {
                    $courseStaffIds[(int)$rr->instanceid][$uid] = true;
                }
            }
        } catch (\Throwable $e) {
            debugging('mod_cbt course staff role lookup skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        $params = ['guest' => 'guest'];
        $courseFilterSql = 'e.courseid > 1';
        if (!empty($cleanCourseIds)) {
            list($inSql, $inParams) = $DB->get_in_or_equal($cleanCourseIds, SQL_PARAMS_NAMED, 'cid');
            $courseFilterSql = "e.courseid {$inSql}";
            $params = array_merge($params, $inParams);
        }

        $sql = "SELECT ue.id, e.courseid, ue.userid
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid
                  JOIN {user} u ON u.id = ue.userid
                 WHERE e.status = 0
                   AND ue.status = 0
                   AND u.deleted = 0
                   AND u.suspended = 0
                   AND u.username <> :guest
                   AND {$courseFilterSql}
              ORDER BY e.courseid ASC, ue.userid ASC";

        $enrolMap = [];
        try {
            $rows = $DB->get_records_sql($sql, $params);
            foreach ($rows as $row) {
                $cid = (int)$row->courseid;
                $uid = (int)$row->userid;
                if ($cid <= 1 || $uid <= 0) {
                    continue;
                }
                if (isset($globalStaffIds[$uid]) || isset($courseStaffIds[$cid][$uid])) {
                    continue;
                }
                $enrolMap[$cid][$uid] = $uid;
            }
        } catch (\Throwable $e) {
            debugging('mod_cbt course enrolment query skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        $finalMap = [];
        foreach ($enrolMap as $cid => $uidSet) {
            $vals = array_values($uidSet);
            sort($vals, SORT_NUMERIC);
            $finalMap[(int)$cid] = $vals;
        }
        return $finalMap;
    }

    /**
     * Batch-fetch explicit CBT room/seat roster entries (mdl_cbt_roster) per CBT ID.
     *
     * @param int[] $cbtIds
     * @return array<int, array<int, array{user_id:int, room_code:string, seat_number:string}>>
     */
    private function get_cbt_roster_map(array $cbtIds): array {
        global $DB;

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $cbtIds), fn($id) => $id > 0)));
        if (empty($cleanIds) || !$DB->get_manager()->table_exists('cbt_roster')) {
            return [];
        }

        $rosterMap = [];
        try {
            list($inSql, $inParams) = $DB->get_in_or_equal($cleanIds, SQL_PARAMS_NAMED, 'rcbt');
            $rows = $DB->get_records_select('cbt_roster', "cbtid {$inSql}", $inParams, 'id ASC');
            foreach ($rows as $r) {
                $cid = (int)$r->cbtid;
                $uid = (int)$r->userid;
                if ($cid > 0 && $uid > 0) {
                    $rosterMap[$cid][] = [
                        'user_id' => $uid,
                        'room_code' => (string)($r->room_code ?? 'LAB-01'),
                        'seat_number' => (string)($r->seat_number ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {
            debugging('mod_cbt cbt_roster batch lookup skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $rosterMap;
    }

    /**
     * Fetch all active standard Moodle Quiz (mdl_quiz) records across courses.
     *
     * @param int $courseid Optional course ID filter (0 for all courses)
     * @return array
     */
    private function fetch_active_moodle_quizzes(int $courseid = 0): array {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('quiz')) {
            return [];
        }

        $hasCourseModules = $dbman->table_exists('course_modules') && $dbman->table_exists('modules');
        $hasDeletionInProgress = $hasCourseModules && $dbman->field_exists('course_modules', 'deletioninprogress');

        $params = [];
        $whereParts = ['q.course >= 1'];
        if ($courseid > 0) {
            $whereParts[] = 'q.course = :courseid';
            $params['courseid'] = $courseid;
        }

        if ($hasCourseModules) {
            if ($hasDeletionInProgress) {
                $whereParts[] = '(cm.id IS NULL OR cm.deletioninprogress = 0)';
            }
            $sql = "SELECT q.id, q.course, q.name, q.intro, q.introformat,
                           q.timeopen, q.timeclose, q.timelimit, q.grade,
                           q.timecreated, q.timemodified
                      FROM {quiz} q
                 LEFT JOIN {modules} m ON m.name = 'quiz'
                 LEFT JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = q.id
                     WHERE " . implode(' AND ', $whereParts) . "
                  ORDER BY q.id ASC";
        } else {
            $sql = "SELECT q.id, q.course, q.name, q.intro, q.introformat,
                           q.timeopen, q.timeclose, q.timelimit, q.grade,
                           q.timecreated, q.timemodified
                      FROM {quiz} q
                     WHERE " . implode(' AND ', $whereParts) . "
                  ORDER BY q.id ASC";
        }

        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Mirror all active standard Moodle Quiz (mdl_quiz) records across all courses
     * and categories (visible and hidden) into mdl_cbt so Aksaventra CBT can list,
     * schedule, proctor, and execute them seamlessly.
     *
     * @param int $courseid Optional filter by course ID (0 for all)
     * @return int Number of mirrored/updated quizzes
     */
    public function sync_moodle_quizzes_to_cbt(int $courseid = 0): int {
        global $DB;

        $this->last_sync_errors = [];

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('cbt') || !$dbman->table_exists('quiz')) {
            return 0;
        }

        $hasQuizIdCol = $dbman->field_exists('cbt', 'quizid');
        $quizzes = $this->fetch_active_moodle_quizzes($courseid);

        $existingConditions = $courseid > 0 ? ['course' => $courseid] : [];
        $existingCbts = $DB->get_records('cbt', $existingConditions, 'id ASC');
        $byQuizId = [];
        $byCourseName = [];
        foreach ($existingCbts as $cbt) {
            if ($hasQuizIdCol && !empty($cbt->quizid)) {
                $byQuizId[(int)$cbt->quizid] = $cbt;
            }
            $key = ((int)$cbt->course) . '::' . strtolower(trim((string)$cbt->name));
            if (!isset($byCourseName[$key])) {
                $byCourseName[$key] = $cbt;
            }
        }

        $now = time();
        $activeQuizIds = [];
        $synced = 0;

        foreach ($quizzes as $quiz) {
            $qid = (int)$quiz->id;
            $cid = (int)$quiz->course;
            $title = self::safe_substr(trim((string)$quiz->name), 250);
            if ($qid <= 0 || $title === '') {
                continue;
            }
            $activeQuizIds[$qid] = true;

            $courseNameKey = $cid . '::' . strtolower($title);
            $existing = null;
            if ($hasQuizIdCol && isset($byQuizId[$qid])) {
                $existing = $byQuizId[$qid];
            } else if (isset($byCourseName[$courseNameKey])) {
                $candidate = $byCourseName[$courseNameKey];
                // Only match by course+name if candidate is not already linked to a different quizid.
                if (!$hasQuizIdCol || empty($candidate->quizid) || (int)$candidate->quizid === $qid) {
                    $existing = $candidate;
                }
            }

            $quizLimit = (int)($quiz->timelimit ?? 0);
            $rawGrade = (float)($quiz->grade ?? 100.0);
            $quizGrade = min(99999.0, max(0.0, $rawGrade));
            $quizModified = (int)($quiz->timemodified ?? 0);

            try {
                if ($existing) {
                    $needsUpdate = false;
                    if ($hasQuizIdCol && (int)($existing->quizid ?? 0) !== $qid) {
                        $existing->quizid = $qid;
                        $needsUpdate = true;
                    }
                    if ($quizModified > (int)($existing->timemodified ?? 0)) {
                        $existing->course = $cid;
                        $existing->name = $title;
                        $existing->intro = (string)($quiz->intro ?? $existing->intro ?? '');
                        $existing->introformat = (int)($quiz->introformat ?? FORMAT_HTML);
                        $existing->timeopen = (int)($quiz->timeopen ?? 0);
                        $existing->timeclose = (int)($quiz->timeclose ?? 0);
                        if ($quizLimit > 0) {
                            $existing->timelimit = $quizLimit;
                        }
                        if ($quizGrade > 0) {
                            $existing->grade = $quizGrade;
                        }
                        $existing->timemodified = $quizModified;
                        $needsUpdate = true;
                    }

                    if ($needsUpdate) {
                        $DB->update_record('cbt', $existing);
                    }
                    $byQuizId[$qid] = $existing;
                    $synced++;
                    continue;
                }

                $tokenSecret = bin2hex(random_bytes(16));
                $activeToken = \mod_cbt\domain\service\token_generator::generate_token($tokenSecret, $now, 900);

                $cbt = new \stdClass();
                $cbt->course = $cid;
                if ($hasQuizIdCol) {
                    $cbt->quizid = $qid;
                }
                $cbt->name = $title;
                $cbt->intro = (string)($quiz->intro ?? '<p>Ujian Moodle Quiz</p>');
                $cbt->introformat = (int)($quiz->introformat ?? FORMAT_HTML);
                $cbt->timeopen = (int)($quiz->timeopen ?? 0);
                $cbt->timeclose = (int)($quiz->timeclose ?? 0);
                $cbt->timelimit = $quizLimit > 0 ? $quizLimit : 5400;
                $cbt->maxstrikes = 3;
                $cbt->tokensecret = $tokenSecret;
                $cbt->active_token = $activeToken;
                $cbt->token_expiry = $now + 900;
                $cbt->grade = $quizGrade > 0 ? $quizGrade : 100.00000;
                $cbt->timecreated = (int)($quiz->timecreated ?: $now);
                $cbt->timemodified = $quizModified ?: $now;

                $cbt->id = (int)$DB->insert_record('cbt', $cbt);
                $byQuizId[$qid] = $cbt;
                $byCourseName[$courseNameKey] = $cbt;
                $synced++;
            } catch (\Throwable $quizErr) {
                $errMsg = "Quiz #{$qid} ({$title}): " . $quizErr->getMessage();
                $this->last_sync_errors[] = $errMsg;
                debugging('mod_cbt quiz mirror error: ' . $errMsg, DEBUG_DEVELOPER);
            }
        }

        // Remove orphaned quiz mirror records whose source mdl_quiz was deleted and have no CBT attempts.
        if ($hasQuizIdCol) {
            $hasAttemptsTable = $dbman->table_exists('cbt_attempts');
            $hasRosterTable = $dbman->table_exists('cbt_roster');
            foreach ($existingCbts as $cbt) {
                $linkedQuizId = (int)($cbt->quizid ?? 0);
                if ($linkedQuizId > 0 && !isset($activeQuizIds[$linkedQuizId])) {
                    $hasAttempts = $hasAttemptsTable
                        && $DB->record_exists('cbt_attempts', ['cbtid' => (int)$cbt->id]);
                    if (!$hasAttempts) {
                        if ($hasRosterTable) {
                            $DB->delete_records('cbt_roster', ['cbtid' => (int)$cbt->id]);
                        }
                        $DB->delete_records('cbt', ['id' => (int)$cbt->id]);
                    }
                }
            }
        }

        return $synced;
    }

    /**
     * Batch-fetch ordered Moodle question IDs attached to standard Moodle Quizzes
     * (compatible with Moodle 4.x/5.x question_references and Moodle 3.9 quiz_slots.questionid).
     *
     * @param int[] $quizids
     * @return array<int, int[]> Map of quizid => ordered list of Moodle question IDs
     */
    public function get_quiz_question_ids_map(array $quizids): array {
        global $DB;

        $cleanIds = [];
        foreach ($quizids as $id) {
            $intId = (int)$id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        if (empty($cleanIds)) {
            return [];
        }

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('quiz_slots') || !$dbman->table_exists('question')) {
            return [];
        }

        $map = [];
        list($insql, $inparams) = $DB->get_in_or_equal(array_values($cleanIds), SQL_PARAMS_NAMED, 'qid');

        try {
            $hasModernRefs = $dbman->table_exists('question_references')
                && $dbman->table_exists('question_bank_entries')
                && $dbman->table_exists('question_versions');

            if ($hasModernRefs) {
                $sql = "SELECT qs.id AS slotid, qs.quizid, qs.slot, q.id AS questionid
                          FROM {quiz_slots} qs
                          JOIN {question_references} qr
                            ON qr.itemid = qs.id
                           AND qr.component = 'mod_quiz'
                           AND qr.questionarea = 'slot'
                          JOIN {question_bank_entries} qbe ON qbe.id = qr.questionbankentryid
                          JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
                          JOIN {question} q ON q.id = qv.questionid
                         WHERE qs.quizid {$insql}
                           AND q.parent = 0
                           AND q.qtype NOT IN ('random', 'description')
                           AND (
                               (qr.version IS NOT NULL AND qv.version = qr.version)
                               OR (
                                   qr.version IS NULL
                                   AND qv.version = (
                                       SELECT MAX(v2.version)
                                         FROM {question_versions} v2
                                        WHERE v2.questionbankentryid = qbe.id
                                          AND v2.status = 'ready'
                                   )
                               )
                           )
                      ORDER BY qs.quizid ASC, qs.slot ASC, qs.id ASC";
                $rows = $DB->get_records_sql($sql, $inparams);
            } else if ($dbman->field_exists('quiz_slots', 'questionid')) {
                $sql = "SELECT qs.id AS slotid, qs.quizid, qs.slot, q.id AS questionid
                          FROM {quiz_slots} qs
                          JOIN {question} q ON q.id = qs.questionid
                         WHERE qs.quizid {$insql}
                           AND q.parent = 0
                           AND q.qtype NOT IN ('random', 'description')
                      ORDER BY qs.quizid ASC, qs.slot ASC, qs.id ASC";
                $rows = $DB->get_records_sql($sql, $inparams);
            } else {
                $rows = [];
            }

            foreach ($rows as $row) {
                $qzid = (int)$row->quizid;
                $questionId = (int)$row->questionid;
                if (!isset($map[$qzid])) {
                    $map[$qzid] = [];
                }
                if (!in_array($questionId, $map[$qzid], true)) {
                    $map[$qzid][] = $questionId;
                }
            }

            // Also resolve Moodle 4.x/5.x random-question quiz slots stored in question_set_references.
            if ($hasModernRefs && $dbman->table_exists('question_set_references')) {
                $setSql = "SELECT qs.id AS slotid, qs.quizid, qsr.filtercondition
                             FROM {quiz_slots} qs
                             JOIN {question_set_references} qsr
                               ON qsr.itemid = qs.id
                              AND qsr.component = 'mod_quiz'
                              AND qsr.questionarea = 'slot'
                            WHERE qs.quizid {$insql}
                         ORDER BY qs.quizid ASC, qs.slot ASC, qs.id ASC";
                $setRows = $DB->get_records_sql($setSql, $inparams);
                $quizCatIds = [];
                $allCatIds = [];
                foreach ($setRows as $sr) {
                    $qzid = (int)$sr->quizid;
                    $fc = json_decode((string)($sr->filtercondition ?? ''), true);
                    if (!is_array($fc)) {
                        continue;
                    }
                    $catIds = [];
                    if (!empty($fc['questioncategoryid'])) {
                        $catIds[] = (int)$fc['questioncategoryid'];
                    }
                    if (!empty($fc['cat']) && is_string($fc['cat'])) {
                        $catParts = explode(',', $fc['cat']);
                        if (!empty($catParts[0]) && is_numeric($catParts[0])) {
                            $catIds[] = (int)$catParts[0];
                        }
                    }
                    if (!empty($fc['filter']['category']['values']) && is_array($fc['filter']['category']['values'])) {
                        foreach ($fc['filter']['category']['values'] as $cv) {
                            if (is_numeric($cv) && (int)$cv > 0) {
                                $catIds[] = (int)$cv;
                            }
                        }
                    }
                    foreach ($catIds as $catId) {
                        if ($catId > 0) {
                            $quizCatIds[$qzid][$catId] = $catId;
                            $allCatIds[$catId] = $catId;
                        }
                    }
                }

                if (!empty($allCatIds)) {
                    list($catInSql, $catInParams) = $DB->get_in_or_equal(array_values($allCatIds), SQL_PARAMS_NAMED, 'qcat');
                    $catQSql = "SELECT q.id AS questionid, qbe.questioncategoryid
                                  FROM {question_bank_entries} qbe
                                  JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
                                  JOIN {question} q ON q.id = qv.questionid
                                 WHERE qbe.questioncategoryid {$catInSql}
                                   AND q.parent = 0
                                   AND q.qtype NOT IN ('random', 'description')
                                   AND qv.status = 'ready'
                                   AND qv.version = (
                                       SELECT MAX(v2.version)
                                         FROM {question_versions} v2
                                        WHERE v2.questionbankentryid = qbe.id
                                          AND v2.status = 'ready'
                                   )
                              ORDER BY q.id ASC";
                    $catQRows = $DB->get_records_sql($catQSql, $catInParams);
                    $qByCat = [];
                    foreach ($catQRows as $cqr) {
                        $qByCat[(int)$cqr->questioncategoryid][] = (int)$cqr->questionid;
                    }
                    foreach ($quizCatIds as $qzid => $catMap) {
                        if (!isset($map[$qzid])) {
                            $map[$qzid] = [];
                        }
                        foreach ($catMap as $catId) {
                            foreach (($qByCat[$catId] ?? []) as $rqid) {
                                if (!in_array($rqid, $map[$qzid], true)) {
                                    $map[$qzid][] = $rqid;
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            debugging('mod_cbt quiz slot question lookup skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $map;
    }

    /**
     * List all available exam schedules (both native mod_cbt and mirrored mod_quiz)
     * with timing, course metadata, and optional ordered question IDs.
     *
     * @param int $courseid Optional filter by course ID (0 for all)
     * @param bool $includeQuestionIds Whether to include ordered Moodle question_ids per exam
     * @return array
     */
    public function list_schedules(int $courseid = 0, bool $includeQuestionIds = false): array {
        global $DB;

        $dbman = $DB->get_manager();
        $hasCbtTable = $dbman->table_exists('cbt');
        $hasQuizTable = $dbman->table_exists('quiz');
        if (!$hasCbtTable && !$hasQuizTable) {
            return [];
        }

        if ($hasCbtTable && $hasQuizTable) {
            try {
                $this->sync_moodle_quizzes_to_cbt($courseid);
            } catch (\Throwable $e) {
                $this->last_sync_errors[] = 'sync_moodle_quizzes_to_cbt: ' . $e->getMessage();
                debugging('mod_cbt quiz mirror sync skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $conditions = $courseid > 0 ? ['course' => $courseid] : [];
        $records = [];
        if ($hasCbtTable) {
            try {
                $records = $DB->get_records('cbt', $conditions, 'timeopen ASC, id DESC');
            } catch (\Throwable $e) {
                $detail = $e->getMessage() . ' ' . (property_exists($e, 'debuginfo') ? (string)$e->debuginfo : '');
                if (stripos($detail, "doesn't exist") !== false || stripos($detail, '1932') !== false) {
                    debugging('mod_cbt table mdl_cbt is missing in storage engine: ' . $detail, DEBUG_DEVELOPER);
                    $records = [];
                } else {
                    throw $e;
                }
            }
        }

        $courses = $DB->get_records_menu('course', null, '', 'id, fullname');
        $hasQuizIdCol = $hasCbtTable && $dbman->field_exists('cbt', 'quizid');

        // Always fetch active mdl_quiz rows so unmirrored quizzes (e.g. if mdl_cbt insert failed or DB is read-only)
        // are NEVER dropped from Aksaventra CBT.
        $activeQuizzes = [];
        if ($hasQuizTable) {
            try {
                $activeQuizzes = $this->fetch_active_moodle_quizzes($courseid);
            } catch (\Throwable $e) {
                $this->last_sync_errors[] = 'fetch_active_moodle_quizzes: ' . $e->getMessage();
                $activeQuizzes = [];
            }
        }

        // Fallback lookup for installations that haven't run DB upgrade yet.
        $quizIdByCourseName = [];
        foreach ($activeQuizzes as $qr) {
            $k = ((int)$qr->course) . '::' . strtolower(trim((string)$qr->name));
            if (!isset($quizIdByCourseName[$k])) {
                $quizIdByCourseName[$k] = (int)$qr->id;
            }
        }

        $resolvedQuizIds = [];
        $seenQuizIds = [];
        $seenCourseNameKeys = [];
        foreach ($records as $rec) {
            $qid = 0;
            if ($hasQuizIdCol && !empty($rec->quizid)) {
                $qid = (int)$rec->quizid;
            } else {
                $k = ((int)$rec->course) . '::' . strtolower(trim((string)$rec->name));
                if (isset($quizIdByCourseName[$k])) {
                    $qid = $quizIdByCourseName[$k];
                }
            }
            $resolvedQuizIds[(int)$rec->id] = $qid;
            if ($qid > 0) {
                $seenQuizIds[$qid] = true;
            }
            $seenCourseNameKeys[((int)$rec->course) . '::' . strtolower(trim((string)$rec->name))] = true;
        }

        // Collect all quiz IDs (mirrored + unmirrored fallback) for batch question lookup.
        $allQuizIdsForLookup = array_values($resolvedQuizIds);
        $fallbackQuizzes = [];
        foreach ($activeQuizzes as $quiz) {
            $qid = (int)$quiz->id;
            $qTitle = trim((string)$quiz->name);
            if ($qid <= 0 || $qTitle === '') {
                continue;
            }
            $courseNameKey = ((int)$quiz->course) . '::' . strtolower($qTitle);
            if (isset($seenQuizIds[$qid]) || isset($seenCourseNameKeys[$courseNameKey])) {
                continue;
            }
            $fallbackQuizzes[] = $quiz;
            $allQuizIdsForLookup[] = $qid;
        }

        $questionIdsByQuiz = $includeQuestionIds
            ? $this->get_quiz_question_ids_map($allQuizIdsForLookup)
            : [];

        // Collect all referenced course IDs and CBT IDs to attach course-enrolled students & room/seat rosters.
        $referencedCourseIds = [];
        $referencedCbtIds = [];
        foreach ($records as $rec) {
            if ((int)($rec->course ?? 0) > 1) {
                $referencedCourseIds[] = (int)$rec->course;
            }
            if ((int)$rec->id > 0) {
                $referencedCbtIds[] = (int)$rec->id;
            }
        }
        foreach ($fallbackQuizzes as $quiz) {
            if ((int)($quiz->course ?? 0) > 1) {
                $referencedCourseIds[] = (int)$quiz->course;
            }
        }
        $enrolledByCourse = $this->get_course_enrolled_student_ids_map($referencedCourseIds);
        $rosterByCbt = $this->get_cbt_roster_map($referencedCbtIds);

        $result = [];
        foreach ($records as $rec) {
            $cid = (int)($rec->course ?? 0);
            $cbtId = (int)$rec->id;
            $quizId = $resolvedQuizIds[$cbtId] ?? 0;
            $duration = (int)($rec->timelimit ?? 0);
            $courseEnrolled = $enrolledByCourse[$cid] ?? [];
            $cbtRoster = $rosterByCbt[$cbtId] ?? [];
            $mergedUserIds = [];
            foreach ($courseEnrolled as $euid) {
                $mergedUserIds[(int)$euid] = (int)$euid;
            }
            foreach ($cbtRoster as $rEntry) {
                $mergedUserIds[(int)$rEntry['user_id']] = (int)$rEntry['user_id'];
            }
            $enrolledUserIds = array_values($mergedUserIds);
            sort($enrolledUserIds, SORT_NUMERIC);

            $item = [
                'id' => $cbtId,
                'course_id' => $cid,
                'course_name' => (string)($courses[$cid] ?? 'Mata Pelajaran'),
                'title' => (string)$rec->name,
                'intro' => (string)($rec->intro ?? ''),
                'time_open' => (int)($rec->timeopen ?? 0),
                'time_close' => (int)($rec->timeclose ?? 0),
                'duration_seconds' => $duration > 0 ? $duration : 5400,
                'max_strikes' => (int)($rec->maxstrikes ?? 3),
                'active_token' => (string)($rec->active_token ?? ''),
                'token_expiry' => (int)($rec->token_expiry ?? 0),
                'max_grade' => (float)($rec->grade ?? 100),
                'moodle_quiz_id' => $quizId,
                'source_type' => $quizId > 0 ? 'quiz' : 'cbt',
                'enrolled_user_ids' => $enrolledUserIds,
                'roster' => $cbtRoster,
            ];

            if ($includeQuestionIds) {
                $item['question_ids'] = ($quizId > 0 && isset($questionIdsByQuiz[$quizId]))
                    ? $questionIdsByQuiz[$quizId]
                    : [];
            }

            $result[] = $item;
        }

        // Append any unmirrored active Moodle Quizzes directly so zero Moodle Quizzes are ever missed.
        $now = time();
        foreach ($fallbackQuizzes as $quiz) {
            $qid = (int)$quiz->id;
            $cid = (int)$quiz->course;
            $duration = (int)($quiz->timelimit ?? 0);
            $syntheticId = 500000 + $qid;
            $fallbackToken = \mod_cbt\domain\service\token_generator::generate_token('QUIZ_' . $qid, $now, 900);

            $item = [
                'id' => $syntheticId,
                'course_id' => $cid,
                'course_name' => (string)($courses[$cid] ?? 'Mata Pelajaran'),
                'title' => self::safe_substr(trim((string)$quiz->name), 250),
                'intro' => (string)($quiz->intro ?? ''),
                'time_open' => (int)($quiz->timeopen ?? 0),
                'time_close' => (int)($quiz->timeclose ?? 0),
                'duration_seconds' => $duration > 0 ? $duration : 5400,
                'max_strikes' => 3,
                'active_token' => $fallbackToken,
                'token_expiry' => $now + 900,
                'max_grade' => (float)($quiz->grade ?? 100),
                'moodle_quiz_id' => $qid,
                'source_type' => 'quiz',
                'enrolled_user_ids' => $enrolledByCourse[$cid] ?? [],
                'roster' => [],
            ];

            if ($includeQuestionIds) {
                $item['question_ids'] = isset($questionIdsByQuiz[$qid]) ? $questionIdsByQuiz[$qid] : [];
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * Create or update an exam schedule (and propagate metadata changes back to linked mdl_quiz).
     *
     * @param array $data [ 'id' => ?int, 'course_id' => int, 'title' => string, 'time_open' => int, 'time_close' => int, 'duration_seconds' => int, 'max_strikes' => int, 'active_token' => string ]
     * @return array [ 'success' => bool, 'cbt_id' => int, 'message' => string ]
     * @throws \moodle_exception
     */
    public function save_schedule(array $data): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');

        $now = time();
        $cbt_id = (int)($data['id'] ?? 0);
        $course_id = (int)($data['course_id'] ?? 0);
        $course_name = trim((string)($data['course_name'] ?? ''));
        if ($course_id <= 1 && $course_name !== '') {
            $courserec = $DB->get_record('course', ['fullname' => $course_name], 'id')
                ?: $DB->get_record('course', ['shortname' => $course_name], 'id');
            if ($courserec && (int)$courserec->id > 1) {
                $course_id = (int)$courserec->id;
            }
        }
        if ($course_id <= 0) {
            $firstcourse = $DB->get_record_sql('SELECT id FROM {course} WHERE id > 1 ORDER BY visible DESC, id ASC', [], IGNORE_MULTIPLE);
            $course_id = $firstcourse ? (int)$firstcourse->id : 1;
        }
        $title = trim((string)($data['title'] ?? 'Ujian CBT'));
        $time_open = (int)($data['time_open'] ?? $now);
        $time_close = (int)($data['time_close'] ?? ($now + 86400));
        $duration = (int)($data['duration_seconds'] ?? 7200);
        $max_strikes = (int)($data['max_strikes'] ?? 3);
        $token = strtoupper(trim((string)($data['active_token'] ?? '')));

        if ($token === '') {
            $token = \mod_cbt\domain\service\token_generator::generate_token('CBT_SECRET', $now, 900);
        }

        $existing = null;
        if ($cbt_id > 0) {
            $existing = $DB->get_record('cbt', ['id' => $cbt_id]);
        }
        if (!$existing && $title !== '') {
            $existing = $DB->get_record('cbt', ['course' => $course_id, 'name' => $title], '*', IGNORE_MULTIPLE);
        }

        if ($existing) {
            $existing->course = $course_id;
            $existing->name = $title;
            $existing->timeopen = $time_open;
            $existing->timeclose = $time_close;
            $existing->timelimit = $duration;
            $existing->maxstrikes = $max_strikes;
            $existing->active_token = $token;
            $existing->token_expiry = $now + 900;
            $existing->timemodified = $now;

            $DB->update_record('cbt', $existing);

            // Propagate schedule updates back to linked Moodle Quiz when present.
            try {
                $dbman = $DB->get_manager();
                if ($dbman->table_exists('quiz')) {
                    $linkedQuiz = null;
                    if ($dbman->field_exists('cbt', 'quizid') && !empty($existing->quizid)) {
                        $linkedQuiz = $DB->get_record('quiz', ['id' => (int)$existing->quizid]);
                    }
                    if ($linkedQuiz) {
                        $linkedQuiz->name = $title;
                        $linkedQuiz->timeopen = $time_open;
                        $linkedQuiz->timeclose = $time_close;
                        $linkedQuiz->timelimit = $duration;
                        $linkedQuiz->timemodified = $now;
                        $DB->update_record('quiz', $linkedQuiz);
                        if (function_exists('rebuild_course_cache')) {
                            rebuild_course_cache((int)$linkedQuiz->course, true);
                        }
                    }
                }
            } catch (\Throwable $e) {
                debugging('mod_cbt linked quiz update skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }

            return [
                'success' => true,
                'cbt_id' => (int)$existing->id,
                'message' => 'Jadwal ujian berhasil diperbarui.',
            ];
        }

        // Create new CBT activity instance
        $cbt = new \stdClass();
        $cbt->course = $course_id;
        if ($DB->get_manager()->field_exists('cbt', 'quizid')) {
            $cbt->quizid = 0;
        }
        $cbt->name = $title;
        $cbt->intro = '<p>Ujian CBT Aksaventra Headless</p>';
        $cbt->introformat = FORMAT_HTML;
        $cbt->timeopen = $time_open;
        $cbt->timeclose = $time_close;
        $cbt->timelimit = $duration;
        $cbt->maxstrikes = $max_strikes;
        $cbt->tokensecret = bin2hex(random_bytes(16));
        $cbt->active_token = $token;
        $cbt->token_expiry = $now + 900;
        $cbt->grade = 100.00000;
        $cbt->timecreated = $now;
        $cbt->timemodified = $now;

        $new_id = (int)$DB->insert_record('cbt', $cbt);

        return [
            'success' => true,
            'cbt_id' => $new_id,
            'message' => 'Jadwal ujian baru berhasil dibuat.',
        ];
    }
}
