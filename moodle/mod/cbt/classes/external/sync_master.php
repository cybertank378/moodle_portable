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

namespace mod_cbt\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_cbt\application\usecase\manage_classes_and_users;
use mod_cbt\application\usecase\manage_exam_schedule;

defined('MOODLE_INTERNAL') || die();

require_once(dirname(__DIR__, 2) . '/compat.php');

/**
 * Unified bidirectional master data sync Web Service for Aksaventra CBT.
 *
 * Supports pulling courses, classes/cohorts, students, CBT exams, and questions,
 * as well as pushing courses and questions from Next.js into Moodle.
 *
 * @package    mod_cbt
 * @copyright  2026 Aksaventra
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_master extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'action' => new external_value(
                PARAM_ALPHANUMEXT,
                'Action: pull_all, pull_categories, pull_courses, pull_classes, pull_students, pull_exams, pull_questions, push_category, push_course, push_question, push_attempt_result, delete_entity, verify_user_credentials'
            ),
            'payload' => new external_value(PARAM_RAW, 'JSON payload', VALUE_DEFAULT, '{}'),
        ]);
    }

    public static function execute(string $action, string $payload = '{}'): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'action' => $action,
            'payload' => $payload,
        ]);

        $data = json_decode($params['payload'], true) ?: [];
        $act = $params['action'];

        switch ($act) {
            case 'pull_categories':
                $result = ['categories' => self::fetch_categories()];
                break;

            case 'pull_courses':
                $result = [
                    'categories' => self::fetch_categories(),
                    'courses' => self::fetch_courses(),
                ];
                break;

            case 'pull_classes':
                $uc = new manage_classes_and_users();
                $result = ['classes' => $uc->list_classes()];
                break;

            case 'pull_students':
                $uc = new manage_classes_and_users();
                $result = ['students' => $uc->list_all_students()];
                break;

            case 'pull_exams':
                $uc = new manage_exam_schedule();
                $exams = $uc->list_schedules(0, true);
                $examSyncErrors = $uc->get_last_sync_errors();
                $referencedIds = [];
                $enrolledUserIdSet = [];
                foreach ($exams as $ex) {
                    if (!empty($ex['question_ids']) && is_array($ex['question_ids'])) {
                        foreach ($ex['question_ids'] as $rqid) {
                            $referencedIds[(int)$rqid] = (int)$rqid;
                        }
                    }
                    if (!empty($ex['enrolled_user_ids']) && is_array($ex['enrolled_user_ids'])) {
                        foreach ($ex['enrolled_user_ids'] as $euid) {
                            $enrolledUserIdSet[(int)$euid] = true;
                        }
                    }
                }
                $examQuestions = !empty($referencedIds)
                    ? self::fetch_questions(array_values($referencedIds))
                    : [];
                $enrolledStudents = [];
                if (!empty($enrolledUserIdSet)) {
                    try {
                        $groupsUc = new manage_classes_and_users();
                        $allStudents = $groupsUc->list_all_students();
                        foreach ($allStudents as $stu) {
                            if (isset($enrolledUserIdSet[(int)($stu['user_id'] ?? 0)])) {
                                $enrolledStudents[] = $stu;
                            }
                        }
                    } catch (\Throwable $e) {
                        debugging('pull_exams enrolled students fetch skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
                    }
                }
                $result = [
                    'exams' => $exams,
                    'questions' => $examQuestions,
                    'students' => $enrolledStudents,
                    'errors' => $examSyncErrors,
                ];
                break;

            case 'pull_questions':
                $result = ['questions' => self::fetch_questions()];
                break;

            case 'push_category':
                \mod_cbt\observer::$suppress_webhook = true;
                try {
                    $res = self::upsert_category($data);
                } finally {
                    \mod_cbt\observer::$suppress_webhook = false;
                }
                return [
                    'success' => $res['success'],
                    'message' => $res['message'],
                    'record_id' => (int)($res['category_id'] ?? 0),
                    'data_json' => json_encode($res),
                ];

            case 'push_course':
                \mod_cbt\observer::$suppress_webhook = true;
                try {
                    $res = self::upsert_course($data);
                } finally {
                    \mod_cbt\observer::$suppress_webhook = false;
                }
                return [
                    'success' => $res['success'],
                    'message' => $res['message'],
                    'record_id' => $res['course_id'],
                    'data_json' => json_encode($res),
                ];

            case 'push_question':
                \mod_cbt\observer::$suppress_webhook = true;
                try {
                    $res = self::upsert_question($data);
                } finally {
                    \mod_cbt\observer::$suppress_webhook = false;
                }
                return [
                    'success' => $res['success'],
                    'message' => $res['message'],
                    'record_id' => $res['question_id'],
                    'data_json' => json_encode($res),
                ];

            case 'push_attempt_result':
                \mod_cbt\observer::$suppress_webhook = true;
                try {
                    $res = self::upsert_attempt_result($data);
                } finally {
                    \mod_cbt\observer::$suppress_webhook = false;
                }
                return [
                    'success' => $res['success'],
                    'message' => $res['message'],
                    'record_id' => (int)($res['attempt_id'] ?? 0),
                    'data_json' => json_encode($res),
                ];

            case 'delete_entity':
                \mod_cbt\observer::$suppress_webhook = true;
                try {
                    $res = self::delete_remote_entity($data);
                } finally {
                    \mod_cbt\observer::$suppress_webhook = false;
                }
                return [
                    'success' => $res['success'],
                    'message' => $res['message'],
                    'record_id' => (int)($data['moodle_id'] ?? 0),
                    'data_json' => json_encode($res),
                ];

            case 'verify_user_credentials':
                $res = self::verify_user_credentials($data);
                return [
                    'success' => $res['valid'],
                    'message' => $res['message'],
                    'record_id' => (int)($res['user_id'] ?? 0),
                    'data_json' => json_encode($res),
                ];

            case 'pull_all':
            default:
                $groupsuc = new manage_classes_and_users();
                $examuc = new manage_exam_schedule();
                $errors = [];

                $categories = [];
                try {
                    $categories = self::fetch_categories();
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('categories', $e);
                }

                $courses = [];
                try {
                    $courses = self::fetch_courses();
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('courses', $e);
                }

                $classes = [];
                try {
                    $classes = $groupsuc->list_classes();
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('classes', $e);
                }

                $students = [];
                try {
                    $students = $groupsuc->list_all_students();
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('students', $e);
                }

                $exams = [];
                try {
                    $exams = $examuc->list_schedules(0, true);
                    $examMirrorErrors = $examuc->get_last_sync_errors();
                    if (!empty($examMirrorErrors)) {
                        foreach ($examMirrorErrors as $me) {
                            $errors[] = 'exams_mirror: ' . $me;
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('exams', $e);
                }

                $questions = [];
                try {
                    $questions = self::fetch_questions();
                    $existingQids = [];
                    foreach ($questions as $qitem) {
                        if (!empty($qitem['id'])) {
                            $existingQids[(int)$qitem['id']] = true;
                        }
                    }
                    $missingQuizQids = [];
                    foreach ($exams as $ex) {
                        if (!empty($ex['question_ids']) && is_array($ex['question_ids'])) {
                            foreach ($ex['question_ids'] as $rqid) {
                                $intQid = (int)$rqid;
                                if ($intQid > 0 && !isset($existingQids[$intQid])) {
                                    $missingQuizQids[$intQid] = $intQid;
                                }
                            }
                        }
                    }
                    if (!empty($missingQuizQids)) {
                        $extraQuestions = self::fetch_questions(array_values($missingQuizQids));
                        foreach ($extraQuestions as $eq) {
                            $questions[] = $eq;
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = self::format_exception('questions', $e);
                }

                $result = [
                    'categories' => $categories,
                    'courses' => $courses,
                    'classes' => $classes,
                    'students' => $students,
                    'exams' => $exams,
                    'questions' => $questions,
                    'errors' => $errors,
                    'synced_at' => time(),
                ];
                break;
        }

        return [
            'success' => true,
            'message' => 'Master data retrieved successfully',
            'record_id' => 0,
            'data_json' => json_encode($result),
        ];
    }

    private static function format_exception(string $section, \Throwable $e): string {
        $msg = $section . ': ' . $e->getMessage();
        if (property_exists($e, 'debuginfo') && !empty($e->debuginfo)) {
            $msg .= ' [' . $e->debuginfo . ']';
        }
        return $msg;
    }

    /**
     * Fetch all Moodle course categories and subcategories (visible and hidden)
     * ordered by depth so parent categories always precede subcategories.
     */
    private static function fetch_categories(): array {
        global $DB;

        $records = $DB->get_records(
            'course_categories',
            null,
            'depth ASC, sortorder ASC, id ASC',
            'id, name, idnumber, parent, depth, visible, sortorder'
        );

        $list = [];
        foreach ($records as $cat) {
            $list[] = [
                'id' => (int)$cat->id,
                'name' => trim((string)$cat->name),
                'id_number' => trim((string)($cat->idnumber ?? '')),
                'parent_id' => (int)($cat->parent ?? 0),
                'depth' => max(1, (int)($cat->depth ?? 1)),
                'is_visible' => ((int)($cat->visible ?? 1) === 1),
                'sort_order' => (int)($cat->sortorder ?? 0),
            ];
        }
        return $list;
    }

    /**
     * Fetch all Moodle courses (both visible and hidden, excluding site course id=1)
     * along with full Course Category (Induk) -> Subcategory hierarchy and visibility.
     */
    private static function fetch_courses(): array {
        global $DB;

        $records = $DB->get_records_select(
            'course',
            'id > 1',
            null,
            'fullname ASC',
            'id, category, fullname, shortname, idnumber, summary, visible'
        );

        $catById = [];
        try {
            $catRecords = $DB->get_records(
                'course_categories',
                null,
                'depth ASC, id ASC',
                'id, name, parent, depth, visible'
            );
            foreach ($catRecords as $cr) {
                $catById[(int)$cr->id] = $cr;
            }
        } catch (\Throwable $e) {
            $catById = [];
        }

        $enrolledByCourse = [];
        try {
            $examScheduleUc = new manage_exam_schedule();
            $allCourseIds = array_map(fn($cr) => (int)$cr->id, array_values($records));
            $enrolledByCourse = $examScheduleUc->get_course_enrolled_student_ids_map($allCourseIds);
        } catch (\Throwable $e) {
            $enrolledByCourse = [];
        }

        // Collect course-assigned teachers (editingteacher, coursecreator, course manager) per course
        $teachersByCourse = [];
        try {
            $teacherRows = $DB->get_records_sql(
                "SELECT ra.id, ctx.instanceid AS courseid, ra.userid
                   FROM {role_assignments} ra
                   JOIN {role} r ON r.id = ra.roleid
                   JOIN {context} ctx ON ctx.id = ra.contextid
                   JOIN {user} u ON u.id = ra.userid
                  WHERE ctx.contextlevel = :ctxlevel
                    AND u.deleted = 0
                    AND u.suspended = 0
                    AND (r.shortname IN ('editingteacher', 'coursecreator', 'manager')
                         OR r.archetype IN ('editingteacher', 'coursecreator', 'manager'))",
                ['ctxlevel' => CONTEXT_COURSE]
            );
            foreach ($teacherRows as $tr) {
                $tcid = (int)$tr->courseid;
                $tuid = (int)$tr->userid;
                if ($tcid > 1 && $tuid > 0) {
                    $teachersByCourse[$tcid][$tuid] = $tuid;
                }
            }
        } catch (\Throwable $e) {
            $teachersByCourse = [];
        }

        $courses = [];
        foreach ($records as $c) {
            $catid = (int)($c->category ?? 0);
            $catObj = $catById[$catid] ?? null;
            $parentCatId = ($catObj && !empty($catObj->parent)) ? (int)$catObj->parent : 0;
            $parentCatObj = ($parentCatId > 0 && isset($catById[$parentCatId])) ? $catById[$parentCatId] : null;

            $courseVisible = ((int)($c->visible ?? 1) === 1);
            $catVisible = $catObj ? ((int)($catObj->visible ?? 1) === 1) : true;
            $parentVisible = $parentCatObj ? ((int)($parentCatObj->visible ?? 1) === 1) : true;

            // Walk all ancestors to compute true Moodle effective visibility for students
            $ancestorsVisible = true;
            $cursor = $catObj;
            $guard = 0;
            while ($cursor && $guard < 10) {
                if ((int)($cursor->visible ?? 1) !== 1) {
                    $ancestorsVisible = false;
                    break;
                }
                $nextParent = (int)($cursor->parent ?? 0);
                $cursor = ($nextParent > 0 && isset($catById[$nextParent])) ? $catById[$nextParent] : null;
                $guard++;
            }

            $courses[] = [
                'id' => (int)$c->id,
                'name' => $c->fullname,
                'short_name' => $c->shortname,
                'course_id_number' => trim((string)($c->idnumber ?? '')),
                'description' => strip_tags((string)($c->summary ?? '')),
                'is_visible' => $courseVisible,
                'effective_visible' => ($courseVisible && $ancestorsVisible),
                'category_id' => $catid,
                'category_name' => $catObj ? trim((string)$catObj->name) : '',
                'category_visible' => $catVisible,
                'parent_category_id' => $parentCatId,
                'parent_category_name' => $parentCatObj ? trim((string)$parentCatObj->name) : '',
                'parent_category_visible' => $parentVisible,
                'enrolled_user_ids' => $enrolledByCourse[(int)$c->id] ?? [],
                'teacher_user_ids' => isset($teachersByCourse[(int)$c->id]) ? array_values($teachersByCourse[(int)$c->id]) : [],
            ];
        }
        return $courses;
    }

    /**
     * Fetch Moodle question bank entries (Moodle 5.x versioned schema with Moodle 3.9/4.x fallback).
     * Supports optional $onlyIds filter (used by pull_exams) and includes category-level contexts.
     *
     * @param int[]|null $onlyIds Optional specific Moodle question IDs to fetch
     * @return array
     */
    private static function fetch_questions(?array $onlyIds = null): array {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('question')) {
            return [];
        }

        $hasVersioning = $dbman->table_exists('question_versions')
            && $dbman->table_exists('question_bank_entries');
        $hasAnswersTable = $dbman->table_exists('question_answers');
        $hasNumericalTable = $dbman->table_exists('question_numerical');
        $hasMcOptionsTable = $dbman->table_exists('qtype_multichoice_options');

        $filterIds = [];
        if (is_array($onlyIds)) {
            foreach ($onlyIds as $oid) {
                $intId = (int)$oid;
                if ($intId > 0) {
                    $filterIds[$intId] = $intId;
                }
            }
            if (empty($filterIds)) {
                return [];
            }
        }

        $sqlParams = [];
        $idFilterSql = '';
        if (!empty($filterIds)) {
            list($insql, $inparams) = $DB->get_in_or_equal(array_values($filterIds), SQL_PARAMS_NAMED, 'fqid');
            $idFilterSql = " AND q.id {$insql}";
            $sqlParams = $inparams;
        }

        $limit = !empty($filterIds) ? max(count($filterIds), 500) : 3000;

        if ($hasVersioning) {
            $sql = "SELECT q.id, q.qtype, q.name, q.questiontext, q.questiontextformat,
                           q.defaultmark, q.generalfeedback, qbe.idnumber AS code,
                           qbe.id AS questionbankentryid, qbe.questioncategoryid, qv.version
                      FROM {question} q
                      JOIN {question_versions} qv ON qv.questionid = q.id
                      JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                     WHERE q.parent = 0
                       AND q.qtype NOT IN ('random', 'description')
                       AND qv.status = 'ready'
                       AND qv.version = (
                           SELECT MAX(v2.version)
                             FROM {question_versions} v2
                            WHERE v2.questionbankentryid = qbe.id
                       )
                       {$idFilterSql}
                  ORDER BY q.id DESC";
            $records = $DB->get_records_sql($sql, $sqlParams, 0, $limit);
        } else {
            $hasLegacyCategory = $dbman->field_exists('question', 'category');
            $hasLegacyHidden = $dbman->field_exists('question', 'hidden');
            $fields = 'q.id, q.name, q.questiontext, q.questiontextformat, q.qtype, q.defaultmark, q.generalfeedback';
            if ($hasLegacyCategory) {
                $fields .= ', q.category AS questioncategoryid';
            }
            $hiddenClause = $hasLegacyHidden ? ' AND q.hidden = 0' : '';
            $sql = "SELECT {$fields}
                      FROM {question} q
                     WHERE q.parent = 0
                       AND q.qtype NOT IN ('random', 'description')
                       {$hiddenClause}
                       {$idFilterSql}
                  ORDER BY q.id DESC";
            $records = $DB->get_records_sql($sql, $sqlParams, 0, $limit);
        }

        // Map question category id -> [course_id, subject name] for Course/Category/Module attribution.
        $catCourseMap = [];
        if ($dbman->table_exists('question_categories')) {
            try {
                $courseRows = $DB->get_records_select('course', 'id > 1', null, '', 'id, fullname');
                $courseNames = [];
                foreach ($courseRows as $co) {
                    $courseNames[(int)$co->id] = trim((string)$co->fullname);
                }
                $categoryNames = [];
                if ($dbman->table_exists('course_categories')) {
                    $catMenu = $DB->get_records_menu('course_categories', null, '', 'id, name');
                    foreach ($catMenu as $catKey => $catName) {
                        $categoryNames[(int)$catKey] = trim((string)$catName);
                    }
                }
                $cmCourseMap = [];
                if ($dbman->table_exists('course_modules')) {
                    $cms = $DB->get_records('course_modules', null, '', 'id, course');
                    foreach ($cms as $cm) {
                        $cmCourseMap[(int)$cm->id] = (int)$cm->course;
                    }
                }
                $catRows = $DB->get_records_sql("
                    SELECT qc.id, ctx.contextlevel, ctx.instanceid
                      FROM {question_categories} qc
                      JOIN {context} ctx ON ctx.id = qc.contextid
                ");
                foreach ($catRows as $cr) {
                    $cid = 0;
                    $ctxLevel = (int)$cr->contextlevel;
                    $instId = (int)$cr->instanceid;
                    if ($ctxLevel === CONTEXT_COURSE) {
                        $cid = $instId;
                    } else if ($ctxLevel === CONTEXT_MODULE && isset($cmCourseMap[$instId])) {
                        $cid = $cmCourseMap[$instId];
                    } else if ($ctxLevel === CONTEXT_COURSECAT && !empty($categoryNames[$instId])) {
                        $catCourseMap[(int)$cr->id] = [
                            'course_id' => 0,
                            'subject' => $categoryNames[$instId],
                        ];
                        continue;
                    }
                    if ($cid > 0 && !empty($courseNames[$cid])) {
                        $catCourseMap[(int)$cr->id] = [
                            'course_id' => $cid,
                            'subject' => $courseNames[$cid],
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $catCourseMap = [];
            }
        }

        $list = [];
        $labels = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

        // Pre-fetch question_answers, qtype_multichoice_options, and question_numerical in bulk chunks
        // to eliminate thousands of sequential N+1 queries over PgBouncer / remote DBs.
        $allQids = [];
        $numericalQids = [];
        foreach ($records as $qRow) {
            $qidInt = (int)$qRow->id;
            if ($qidInt > 0) {
                $allQids[] = $qidInt;
                if ($qRow->qtype === 'numerical') {
                    $numericalQids[] = $qidInt;
                }
            }
        }

        $answersByQuestionId = [];
        if ($hasAnswersTable && !empty($allQids)) {
            foreach (array_chunk($allQids, 500) as $qChunk) {
                try {
                    $ansRows = $DB->get_records_list('question_answers', 'question', $qChunk, 'id ASC');
                    foreach ($ansRows as $ar) {
                        $answersByQuestionId[(int)$ar->question][] = $ar;
                    }
                } catch (\Throwable $e) {
                    // Fallback gracefully
                }
            }
        }

        $mcSingleByQuestionId = [];
        if ($hasMcOptionsTable && !empty($allQids)) {
            foreach (array_chunk($allQids, 500) as $qChunk) {
                try {
                    $mcRows = $DB->get_records_list('qtype_multichoice_options', 'questionid', $qChunk, '', 'id, questionid, single');
                    foreach ($mcRows as $mr) {
                        if (isset($mr->single)) {
                            $mcSingleByQuestionId[(int)$mr->questionid] = ((int)$mr->single === 1);
                        }
                    }
                } catch (\Throwable $e) {
                    // Fallback gracefully
                }
            }
        }

        $numToleranceByAnswer = [];
        $numToleranceByQuestion = [];
        if ($hasNumericalTable && !empty($numericalQids)) {
            foreach (array_chunk($numericalQids, 500) as $numChunk) {
                try {
                    $numRows = $DB->get_records_list('question_numerical', 'question', $numChunk);
                    foreach ($numRows as $nr) {
                        if (isset($nr->tolerance) && is_numeric($nr->tolerance)) {
                            $tolVal = (float)$nr->tolerance;
                            if (!empty($nr->answer)) {
                                $numToleranceByAnswer[(int)$nr->answer] = $tolVal;
                            }
                            if (!empty($nr->question) && !isset($numToleranceByQuestion[(int)$nr->question])) {
                                $numToleranceByQuestion[(int)$nr->question] = $tolVal;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Fallback gracefully
                }
            }
        }

        foreach ($records as $q) {
            $qid = (int)$q->id;
            $answers = $answersByQuestionId[$qid] ?? [];

            $options = [];
            $idx = 0;
            $positiveCount = 0;
            $primaryAnswerId = 0;
            $highestFraction = -1.0;

            foreach ($answers as $ans) {
                $frac = (float)$ans->fraction;
                $isCorrect = $frac > 0.0;
                if ($isCorrect) {
                    $positiveCount++;
                }
                if ($frac > $highestFraction) {
                    $highestFraction = $frac;
                    $primaryAnswerId = (int)$ans->id;
                }

                $options[] = [
                    'id' => 'moodle-ans-' . $ans->id,
                    'label' => $labels[$idx] ?? (string)($idx + 1),
                    'text' => self::clean_question_html((string)$ans->answer, 'answer', (int)$ans->id),
                    'fraction' => $frac,
                    'isCorrect' => $isCorrect,
                ];
                $idx++;
            }

            // Determine CBT question type (map multi-response multichoice -> mcma).
            $effectiveType = (string)$q->qtype;
            if ($effectiveType === 'multichoice') {
                $isSingle = array_key_exists($qid, $mcSingleByQuestionId)
                    ? $mcSingleByQuestionId[$qid]
                    : ($positiveCount <= 1);
                if (!$isSingle) {
                    $effectiveType = 'mcma';
                }
            }

            // Retrieve tolerance metadata for numerical questions from preloaded mdl_question_numerical map.
            $tolerance = null;
            if ($q->qtype === 'numerical') {
                if ($primaryAnswerId > 0 && isset($numToleranceByAnswer[$primaryAnswerId])) {
                    $tolerance = $numToleranceByAnswer[$primaryAnswerId];
                } else if (isset($numToleranceByQuestion[$qid])) {
                    $tolerance = $numToleranceByQuestion[$qid];
                } else {
                    $tolerance = 0.0;
                }
            }

            $code = (isset($q->code) && trim((string)$q->code) !== '')
                ? trim((string)$q->code)
                : ('MDL-Q-' . $qid);

            $courseMeta = (isset($q->questioncategoryid) && isset($catCourseMap[(int)$q->questioncategoryid]))
                ? $catCourseMap[(int)$q->questioncategoryid]
                : ['course_id' => 0, 'subject' => 'Umum'];

            $list[] = [
                'id' => $qid,
                'questionbankentryid' => (int)($q->questionbankentryid ?? 0),
                'version' => (int)($q->version ?? 1),
                'course_id' => (int)$courseMeta['course_id'],
                'subject' => (string)$courseMeta['subject'],
                'code' => $code,
                'name' => $q->name,
                'type' => $effectiveType,
                'stem' => self::clean_question_html((string)$q->questiontext, 'questiontext', $qid),
                'points' => (float)($q->defaultmark ?: 1.0),
                'tolerance' => $tolerance,
                'explanation' => self::clean_question_html((string)($q->generalfeedback ?? ''), 'generalfeedback', $qid),
                'options' => $options,
            ];
        }

        return $list;
    }

    /**
     * Resolves @@PLUGINFILE@@/<filename> into inline data:image/...;base64,... URIs
     * and strips noisy wrapper HTML (<div>, <span>, <p>, <font>) while preserving <img>, <svg>, <table>, <sub>, <sup>.
     */
    private static function clean_question_html(string $raw_html, string $filearea = 'questiontext', int $itemid = 0): string {
        global $DB;
        $html = trim($raw_html);
        if ($html === '') {
            return '';
        }

        if (strpos($html, '@@PLUGINFILE@@/') !== false && $itemid > 0 && function_exists('get_file_storage')) {
            try {
                $fs = get_file_storage();
                $file_records = $DB->get_records_select(
                    'files',
                    "component = 'question' AND filearea = ? AND itemid = ? AND filename <> '.'",
                    [$filearea, $itemid],
                    'id ASC',
                    'id, filename, mimetype, filesize'
                );
                foreach ($file_records as $frec) {
                    $fname = (string)$frec->filename;
                    if ($fname === '' || (int)$frec->filesize > 2097152) {
                        continue;
                    }
                    $stored = $fs->get_file_by_id((int)$frec->id);
                    if ($stored) {
                        $content = $stored->get_content();
                        if ($content !== false && $content !== '') {
                            $mime = !empty($frec->mimetype) ? (string)$frec->mimetype : 'image/jpeg';
                            $data_uri = 'data:' . $mime . ';base64,' . base64_encode($content);
                            $html = str_replace(
                                ['@@PLUGINFILE@@/' . $fname, '@@PLUGINFILE@@/' . rawurlencode($fname)],
                                $data_uri,
                                $html
                            );
                        }
                    }
                }
            } catch (\Throwable $e) {
                debugging('clean_question_html file resolution skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $html = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
        $html = preg_replace('/<\/(?:p|div|li|h[1-6])>/i', "\n", $html) ?? $html;
        $html = preg_replace('/<!--[\s\S]*?-->/', '', $html) ?? $html;
        $html = preg_replace('/<\/?(?:div|span|p|font|o:p|center|section|article)(?:\s[^>]*)?>/i', '', $html) ?? $html;
        $html = preg_replace('/\s+(?:border|align|hspace|vspace)="[^"]*"/i', '', $html) ?? $html;

        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = str_replace("\xC2\xA0", ' ', $html);

        $lines = array_map(fn($l) => trim((string)(preg_replace('/[ \t]+/', ' ', $l) ?? $l)), explode("\n", $html));
        $html = trim((string)(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? implode("\n", $lines)));

        return $html;
    }

    /**
     * Create or update a Moodle Course Category (Induk) or Subcategory,
     * including Moodle Hide/Unhide visibility propagation.
     */
    private static function upsert_category(array $data): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $moodleCatId = (int)($data['moodle_category_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $idnumber = trim((string)($data['id_number'] ?? ''));
        $parentMoodleId = max(0, (int)($data['parent_moodle_id'] ?? 0));
        if ($parentMoodleId > 0 && !$DB->record_exists('course_categories', ['id' => $parentMoodleId])) {
            $parentMoodleId = 0;
        }

        $hasVisibleFlag = array_key_exists('is_visible', $data) || array_key_exists('visible', $data);
        $rawVisible = array_key_exists('is_visible', $data)
            ? $data['is_visible']
            : ($data['visible'] ?? 1);
        $visibleInt = (!empty($rawVisible) && $rawVisible !== '0' && $rawVisible !== 'false') ? 1 : 0;

        $existing = null;
        if ($moodleCatId > 0) {
            $existing = $DB->get_record('course_categories', ['id' => $moodleCatId]);
        }
        if (!$existing && $name !== '') {
            $existing = $DB->get_record(
                'course_categories',
                ['name' => $name, 'parent' => $parentMoodleId],
                '*',
                IGNORE_MULTIPLE
            );
        }

        if ($existing) {
            $catId = (int)$existing->id;
            $updateFields = [];
            if ($name !== '') {
                $updateFields['name'] = $name;
            }
            if (array_key_exists('id_number', $data)) {
                $updateFields['idnumber'] = $idnumber;
            }
            if (array_key_exists('parent_moodle_id', $data) && $parentMoodleId !== $catId) {
                $updateFields['parent'] = $parentMoodleId;
            }

            try {
                if (class_exists('\core_course_category')) {
                    $catObj = \core_course_category::get($catId, MUST_EXIST, true);
                    if (!empty($updateFields)) {
                        $catObj->update($updateFields);
                    }
                    if ($hasVisibleFlag) {
                        if ($visibleInt === 1 && !(int)$catObj->visible) {
                            $catObj->show();
                        } else if ($visibleInt === 0 && (int)$catObj->visible) {
                            $catObj->hide();
                        }
                    }
                } else {
                    throw new \RuntimeException('core_course_category unavailable');
                }
            } catch (\Throwable $e) {
                if ($name !== '') {
                    $existing->name = $name;
                }
                if (array_key_exists('id_number', $data)) {
                    $existing->idnumber = $idnumber;
                }
                if ($hasVisibleFlag) {
                    $existing->visible = $visibleInt;
                    $existing->visibleold = $visibleInt;
                }
                $existing->timemodified = time();
                $DB->update_record('course_categories', $existing);
                if (class_exists('\cache_helper')) {
                    \cache_helper::purge_by_event('changesincoursecat');
                    \cache_helper::purge_by_event('changesincourse');
                }
            }

            return [
                'success' => true,
                'category_id' => $catId,
                'is_visible' => $hasVisibleFlag ? ($visibleInt === 1) : ((int)$existing->visible === 1),
                'message' => "Kategori {$existing->name} diperbarui di Moodle.",
            ];
        }

        if ($name === '') {
            return [
                'success' => false,
                'category_id' => 0,
                'message' => 'Nama kategori wajib diisi.',
            ];
        }

        $createdId = 0;
        try {
            if (class_exists('\core_course_category')) {
                $created = \core_course_category::create([
                    'name' => $name,
                    'idnumber' => $idnumber,
                    'parent' => $parentMoodleId,
                    'visible' => $hasVisibleFlag ? $visibleInt : 1,
                ]);
                $createdId = (int)$created->id;
                if ($hasVisibleFlag && $visibleInt === 0 && (int)$created->visible === 1) {
                    $created->hide();
                }
            } else {
                throw new \RuntimeException('core_course_category unavailable');
            }
        } catch (\Throwable $e) {
            $parentRec = $parentMoodleId > 0 ? $DB->get_record('course_categories', ['id' => $parentMoodleId]) : null;
            $now = time();
            $catrec = new \stdClass();
            $catrec->name = $name;
            $catrec->idnumber = $idnumber;
            $catrec->description = '';
            $catrec->descriptionformat = FORMAT_HTML;
            $catrec->parent = $parentRec ? (int)$parentRec->id : 0;
            $catrec->sortorder = 10000;
            $catrec->coursecount = 0;
            $catrec->visible = $hasVisibleFlag ? $visibleInt : 1;
            $catrec->visibleold = $catrec->visible;
            $catrec->timemodified = $now;
            $catrec->depth = $parentRec ? ((int)$parentRec->depth + 1) : 1;
            $catrec->path = $parentRec ? ((string)$parentRec->path) : '';
            $createdId = (int)$DB->insert_record('course_categories', $catrec);
            $catrec->id = $createdId;
            $catrec->path = ($parentRec ? rtrim((string)$parentRec->path, '/') : '') . '/' . $createdId;
            $DB->update_record('course_categories', $catrec);
            if (function_exists('fix_course_sortorder')) {
                fix_course_sortorder();
            }
        }

        return [
            'success' => true,
            'category_id' => $createdId,
            'is_visible' => $hasVisibleFlag ? ($visibleInt === 1) : true,
            'message' => "Kategori {$name} berhasil dibuat di Moodle.",
        ];
    }

    /**
     * Create or update a Moodle course from Next.js Subject with Category/Subcategory and Course ID (idnumber).
     */
    private static function upsert_course(array $data): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $moodleCourseId = (int)($data['moodle_course_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new \moodle_exception('invalidcourse', 'error');
        }

        $courseIdNumber = trim((string)($data['course_id_number'] ?? ($data['idnumber'] ?? '')));
        $shortname = trim((string)($data['short_name'] ?? ''));
        if ($shortname === '') {
            $shortname = $courseIdNumber !== ''
                ? $courseIdNumber
                : strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name));
        }

        // Resolve target Moodle Category / Subcategory ID if provided.
        $targetCategoryId = (int)($data['moodle_category_id'] ?? ($data['category_id'] ?? 0));
        if ($targetCategoryId > 0 && !$DB->record_exists('course_categories', ['id' => $targetCategoryId])) {
            $targetCategoryId = 0;
        }
        if ($targetCategoryId <= 0) {
            $parentCatName = trim((string)($data['parent_category_name'] ?? ''));
            $subCatName = trim((string)($data['subcategory_name'] ?? ($data['category_name'] ?? '')));
            $parentCatId = 0;
            if ($parentCatName !== '') {
                $pRes = self::upsert_category([
                    'name' => $parentCatName,
                    'parent_moodle_id' => 0,
                ]);
                $parentCatId = (int)($pRes['category_id'] ?? 0);
            }
            if ($subCatName !== '') {
                $sRes = self::upsert_category([
                    'name' => $subCatName,
                    'parent_moodle_id' => $parentCatId,
                ]);
                $targetCategoryId = (int)($sRes['category_id'] ?? 0);
            } else if ($parentCatId > 0) {
                $targetCategoryId = $parentCatId;
            }
        }

        $existing = null;
        if ($moodleCourseId > 1) {
            $existing = $DB->get_record('course', ['id' => $moodleCourseId]);
        }
        if (!$existing && $courseIdNumber !== '') {
            $existing = $DB->get_record('course', ['idnumber' => $courseIdNumber], '*', IGNORE_MULTIPLE);
        }
        if (!$existing) {
            $existing = $DB->get_record('course', ['fullname' => $name], '*', IGNORE_MULTIPLE);
        }
        if (!$existing) {
            $existing = $DB->get_record('course', ['shortname' => $shortname], '*', IGNORE_MULTIPLE);
        }

        $hasVisibleFlag = array_key_exists('is_visible', $data) || array_key_exists('visible', $data);
        $rawVisible = array_key_exists('is_visible', $data)
            ? $data['is_visible']
            : ($data['visible'] ?? 1);
        $visibleInt = (!empty($rawVisible) && $rawVisible !== '0' && $rawVisible !== 'false') ? 1 : 0;

        if ($existing) {
            $courseupdate = new \stdClass();
            $courseupdate->id = (int)$existing->id;
            $courseupdate->fullname = $name;
            if (!empty($data['short_name'])) {
                $courseupdate->shortname = $shortname;
            }
            if (array_key_exists('course_id_number', $data) || array_key_exists('idnumber', $data)) {
                $courseupdate->idnumber = $courseIdNumber;
            }
            if ($targetCategoryId > 0) {
                $courseupdate->category = $targetCategoryId;
            }
            if (array_key_exists('description', $data)) {
                $courseupdate->summary = (string)$data['description'];
            }
            if ($hasVisibleFlag) {
                $courseupdate->visible = $visibleInt;
                $courseupdate->visibleold = $visibleInt;
            }

            try {
                update_course($courseupdate);
            } catch (\Throwable $e) {
                $existing->fullname = $name;
                if (!empty($data['short_name'])) {
                    $existing->shortname = $shortname;
                }
                if (array_key_exists('course_id_number', $data) || array_key_exists('idnumber', $data)) {
                    $existing->idnumber = $courseIdNumber;
                }
                if ($targetCategoryId > 0) {
                    $existing->category = $targetCategoryId;
                }
                $existing->summary = (string)($data['description'] ?? $existing->summary);
                if ($hasVisibleFlag) {
                    $existing->visible = $visibleInt;
                    $existing->visibleold = $visibleInt;
                }
                $existing->timemodified = time();
                $DB->update_record('course', $existing);
                if (function_exists('rebuild_course_cache')) {
                    rebuild_course_cache((int)$existing->id, true);
                }
                if (class_exists('\cache_helper')) {
                    \cache_helper::purge_by_event('changesincourse');
                }
            }
            return [
                'success' => true,
                'course_id' => (int)$existing->id,
                'category_id' => $targetCategoryId > 0 ? $targetCategoryId : (int)$existing->category,
                'message' => "Mata pelajaran {$name} diperbarui di Moodle.",
            ];
        }

        // Ensure a valid category exists
        if ($targetCategoryId <= 0) {
            $category = $DB->get_record_sql('SELECT id FROM {course_categories} ORDER BY id ASC', [], IGNORE_MULTIPLE);
            $targetCategoryId = $category ? (int)$category->id : 1;
        }

        $uniqueShortname = $shortname;
        if ($DB->record_exists('course', ['shortname' => $uniqueShortname])) {
            $uniqueShortname = $shortname . '-' . substr((string)time(), -4);
        }

        $coursedata = new \stdClass();
        $coursedata->category = $targetCategoryId;
        $coursedata->fullname = $name;
        $coursedata->shortname = $uniqueShortname;
        $coursedata->idnumber = $courseIdNumber;
        $coursedata->summary = (string)($data['description'] ?? '');
        $coursedata->summaryformat = FORMAT_HTML;
        $coursedata->format = 'topics';
        $coursedata->visible = $hasVisibleFlag ? $visibleInt : 1;
        $coursedata->visibleold = $coursedata->visible;

        $created = create_course($coursedata);

        return [
            'success' => true,
            'course_id' => (int)$created->id,
            'category_id' => (int)$created->category,
            'message' => "Mata pelajaran {$name} berhasil dibuat di Moodle.",
        ];
    }

    /**
     * Resolve or provision a valid Moodle 5.x question category ID for a course/subject.
     * In Moodle 5.x, question categories belong to a CONTEXT_MODULE (mod_qbank) context.
     * Falls back gracefully to Moodle 4.x / existing categories if needed.
     */
    private static function resolve_default_question_category(array $data): int {
        global $DB, $CFG;
        require_once($CFG->libdir . '/questionlib.php');

        // 1. Resolve target course from moodle_course_id or subject name.
        $course = null;
        $courseid = (int)($data['moodle_course_id'] ?? 0);
        if ($courseid > 1) {
            $course = $DB->get_record('course', ['id' => $courseid]);
        }
        if (!$course && !empty($data['subject'])) {
            $subj = trim((string)$data['subject']);
            $course = $DB->get_record('course', ['fullname' => $subj]);
            if (!$course) {
                $course = $DB->get_record('course', ['shortname' => $subj]);
            }
        }
        if (!$course) {
            $course = $DB->get_record_sql(
                'SELECT * FROM {course} WHERE id > 1 ORDER BY visible DESC, id ASC',
                [],
                IGNORE_MULTIPLE
            );
        }
        if (!$course) {
            $course = get_site();
        }

        // 2. Moodle 5.x native shared Question Bank module (mod_qbank / CONTEXT_MODULE).
        if ($course && class_exists('\core_question\local\bank\question_bank_helper')) {
            try {
                $modinfo = get_fast_modinfo($course);
                $qbankmodname = \core_question\local\bank\question_bank_helper::get_default_question_bank_activity_name();
                $qbanks = $modinfo->get_instances_of($qbankmodname);
                $cm = !empty($qbanks) ? reset($qbanks) : null;

                if (!$cm) {
                    $cm = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
                }

                if ($cm) {
                    $modcontext = \context_module::instance($cm->id);
                    $cat = question_get_default_category($modcontext->id, true);
                    if ($cat && !empty($cat->id)) {
                        return (int)$cat->id;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to legacy/direct category lookup below.
            }
        }

        // 3. Fallback for Moodle 3.9 / 4.x course context lookup.
        if ($course) {
            try {
                $coursecontext = \context_course::instance($course->id);
                $existingcat = $DB->get_record_select(
                    'question_categories',
                    'contextid = ? AND parent <> 0',
                    [$coursecontext->id],
                    'id ASC',
                    '*',
                    IGNORE_MULTIPLE
                );
                if ($existingcat) {
                    return (int)$existingcat->id;
                }
                if (!class_exists('\core_question\local\bank\question_bank_helper') && function_exists('question_get_default_category')) {
                    $legacycat = question_get_default_category($coursecontext->id, true);
                    if ($legacycat && !empty($legacycat->id)) {
                        return (int)$legacycat->id;
                    }
                }
            } catch (\Throwable $e) {
                // Continue to generic fallback.
            }
        }

        // 4. Use any existing non-top category if available.
        $anycat = $DB->get_record_select('question_categories', 'parent <> 0', null, 'id ASC', '*', IGNORE_MULTIPLE);
        if ($anycat) {
            return (int)$anycat->id;
        }

        // 5. Last resort: create top + default category on course or system context.
        $ctxid = $course ? \context_course::instance($course->id)->id : \context_system::instance()->id;
        $top = $DB->get_record('question_categories', ['contextid' => $ctxid, 'parent' => 0]);
        if (!$top) {
            $top = new \stdClass();
            $top->name = 'top';
            $top->info = '';
            $top->infoformat = FORMAT_HTML;
            $top->contextid = $ctxid;
            $top->parent = 0;
            $top->sortorder = 0;
            $top->stamp = make_unique_id_code();
            $top->id = (int)$DB->insert_record('question_categories', $top);
        }

        $defaultcat = new \stdClass();
        $defaultcat->name = 'Default for Aksaventra CBT';
        $defaultcat->info = 'Kategori bank soal default untuk sinkronisasi Aksaventra CBT.';
        $defaultcat->infoformat = FORMAT_HTML;
        $defaultcat->contextid = $ctxid;
        $defaultcat->parent = (int)$top->id;
        $defaultcat->sortorder = 999;
        $defaultcat->stamp = make_unique_id_code();
        return (int)$DB->insert_record('question_categories', $defaultcat);
    }

    /**
     * Create or update a question in Moodle 5.x question tables from Next.js Question Bank.
     * Registers mdl_question_bank_entries & mdl_question_versions, distributes MCMA fractions
     * proportionally per Moodle rules, sets mdl_qtype_multichoice_options.single, and stores
     * numerical tolerance in mdl_question_numerical.
     */
    private static function upsert_question(array $data): array {
        global $DB, $USER;

        $dbman = $DB->get_manager();
        $now = time();
        $ownerid = !empty($USER->id) ? (int)$USER->id : 2;
        $moodleid = (int)($data['moodle_question_id'] ?? 0);
        $stem = (string)($data['stem'] ?? '');
        $rawType = strtolower(trim((string)($data['type'] ?? 'multichoice')));
        $points = (float)($data['points'] ?? 1.0);
        $code = trim((string)($data['code'] ?? 'CBT-Q-' . $now));
        $explanation = (string)($data['explanation'] ?? '');
        $options = is_array($data['options'] ?? null) ? $data['options'] : [];
        $tolerance = (isset($data['tolerance']) && is_numeric($data['tolerance'])) ? (float)$data['tolerance'] : 0.0;

        // Normalize CBT question type -> Moodle native qtype.
        $isMcma = in_array($rawType, ['mcma', 'multichoice_multi'], true);
        if (in_array($rawType, ['mcma', 'multichoice_multi', 'multichoice_single', 'multichoice'], true)) {
            $moodleQtype = 'multichoice';
        } else {
            $moodleQtype = $rawType;
        }

        // Count correct options to validate MCMA vs single choice.
        $totalCorrect = 0;
        foreach ($options as $opt) {
            if (!empty($opt['isCorrect'])) {
                $totalCorrect++;
            }
        }
        if ($moodleQtype === 'multichoice' && $totalCorrect > 1) {
            $isMcma = true;
        }

        $hasVersioning = $dbman->table_exists('question_bank_entries')
            && $dbman->table_exists('question_versions');
        $qbeid = 0;
        $version = 1;
        $categoryid = 0;

        // Try matching existing question by moodle_question_id or by bank entry idnumber.
        $existingQ = null;
        if ($moodleid > 0) {
            $existingQ = $DB->get_record('question', ['id' => $moodleid]);
        }
        if (!$existingQ && $hasVersioning && $code !== '') {
            $existingEntry = $DB->get_record('question_bank_entries', ['idnumber' => $code], '*', IGNORE_MULTIPLE);
            if ($existingEntry) {
                $latestVer = $DB->get_record_sql(
                    "SELECT * FROM {question_versions} WHERE questionbankentryid = ? ORDER BY version DESC",
                    [$existingEntry->id],
                    IGNORE_MULTIPLE
                );
                if ($latestVer) {
                    $existingQ = $DB->get_record('question', ['id' => $latestVer->questionid]);
                    $qbeid = (int)$existingEntry->id;
                    $version = (int)$latestVer->version;
                    $categoryid = (int)$existingEntry->questioncategoryid;
                }
            }
        }

        if ($existingQ) {
            $existingQ->name = $code;
            $existingQ->questiontext = $stem;
            $existingQ->defaultmark = $points;
            $existingQ->generalfeedback = $explanation;
            $existingQ->qtype = $moodleQtype;
            $existingQ->timemodified = $now;
            $existingQ->modifiedby = $ownerid;
            $DB->update_record('question', $existingQ);
            $qid = (int)$existingQ->id;

            // Auto-heal missing Moodle 5 bank entry/version rows on legacy pushed questions.
            if ($hasVersioning) {
                $qvExisting = $DB->get_record('question_versions', ['questionid' => $qid], '*', IGNORE_MULTIPLE);
                if ($qvExisting) {
                    $qbeid = (int)$qvExisting->questionbankentryid;
                    $version = (int)$qvExisting->version;
                    if ($qvExisting->status !== 'ready') {
                        $qvExisting->status = 'ready';
                        $DB->update_record('question_versions', $qvExisting);
                    }
                    $entryRec = $DB->get_record('question_bank_entries', ['id' => $qbeid]);
                    if ($entryRec) {
                        $categoryid = (int)$entryRec->questioncategoryid;
                    }
                } else {
                    $categoryid = self::resolve_default_question_category($data);
                    $idnumber = $code !== '' ? $code : null;
                    if ($idnumber !== null && $DB->record_exists('question_bank_entries', [
                        'questioncategoryid' => $categoryid,
                        'idnumber' => $idnumber,
                    ])) {
                        $idnumber = $idnumber . '-' . $qid;
                    }
                    $qbe = new \stdClass();
                    $qbe->questioncategoryid = $categoryid;
                    $qbe->idnumber = $idnumber;
                    $qbe->ownerid = $ownerid;
                    if ($dbman->field_exists('question_bank_entries', 'nextversion')) {
                        $qbe->nextversion = 2;
                    }
                    $qbeid = (int)$DB->insert_record('question_bank_entries', $qbe);

                    $qv = new \stdClass();
                    $qv->questionbankentryid = $qbeid;
                    $qv->version = 1;
                    $qv->questionid = $qid;
                    $qv->status = 'ready';
                    $DB->insert_record('question_versions', $qv);
                    $version = 1;
                }
            }
        } else {
            $hasLegacyCategory = $dbman->field_exists('question', 'category');
            $hasLegacyVersion = $dbman->field_exists('question', 'version');
            $hasLegacyHidden = $dbman->field_exists('question', 'hidden');

            if ($hasLegacyCategory || $hasVersioning) {
                $categoryid = self::resolve_default_question_category($data);
            }

            $q = new \stdClass();
            $q->parent = 0;
            if ($hasLegacyCategory) {
                $q->category = $categoryid;
            }
            $q->name = $code;
            $q->questiontext = $stem;
            $q->questiontextformat = FORMAT_HTML;
            $q->generalfeedback = $explanation;
            $q->generalfeedbackformat = FORMAT_HTML;
            $q->defaultmark = $points;
            $q->penalty = 0.3333333;
            $q->qtype = $moodleQtype;
            $q->length = 1;
            $q->stamp = make_unique_id_code();
            if ($hasLegacyVersion) {
                $q->version = make_unique_id_code();
            }
            if ($hasLegacyHidden) {
                $q->hidden = 0;
            }
            $q->timecreated = $now;
            $q->timemodified = $now;
            $q->createdby = $ownerid;
            $q->modifiedby = $ownerid;
            $qid = (int)$DB->insert_record('question', $q);

            // Register question natively in Moodle 4.x/5.x question_bank_entries & question_versions.
            if ($hasVersioning) {
                if ($categoryid <= 0) {
                    $categoryid = self::resolve_default_question_category($data);
                }
                $idnumber = $code !== '' ? $code : null;
                if ($idnumber !== null && $DB->record_exists('question_bank_entries', [
                    'questioncategoryid' => $categoryid,
                    'idnumber' => $idnumber,
                ])) {
                    $idnumber = $idnumber . '-' . $qid;
                }

                $qbe = new \stdClass();
                $qbe->questioncategoryid = $categoryid;
                $qbe->idnumber = $idnumber;
                $qbe->ownerid = $ownerid;
                if ($dbman->field_exists('question_bank_entries', 'nextversion')) {
                    $qbe->nextversion = 2;
                }
                $qbeid = (int)$DB->insert_record('question_bank_entries', $qbe);

                $qv = new \stdClass();
                $qv->questionbankentryid = $qbeid;
                $qv->version = 1;
                $qv->questionid = $qid;
                $qv->status = 'ready';
                $DB->insert_record('question_versions', $qv);
                $version = 1;
            }
        }

        // Sync question_answers with Moodle 5 proportional fraction rules.
        $DB->delete_records('question_answers', ['question' => $qid]);
        if ($moodleQtype === 'numerical' && $dbman->table_exists('question_numerical')) {
            $DB->delete_records('question_numerical', ['question' => $qid]);
        }

        // Handle numerical questions that pass scalar 'answer' without options array.
        if ($moodleQtype === 'numerical' && empty($options) && isset($data['answer'])) {
            $options = [[
                'text' => (string)$data['answer'],
                'isCorrect' => true,
                'tolerance' => $tolerance,
            ]];
            $totalCorrect = 1;
        }

        $mcmaPositive = ($totalCorrect > 0) ? round(1.0 / $totalCorrect, 7) : 0.0;
        $mcmaNegative = ($totalCorrect > 0) ? round(-1.0 / $totalCorrect, 7) : 0.0;

        foreach ($options as $opt) {
            $isCorrect = !empty($opt['isCorrect']);
            if ($moodleQtype === 'multichoice' && $isMcma) {
                $fraction = $isCorrect ? $mcmaPositive : $mcmaNegative;
            } else if ($moodleQtype === 'multichoice') {
                $fraction = $isCorrect ? 1.0 : 0.0;
            } else if (isset($opt['fraction']) && is_numeric($opt['fraction'])) {
                $fraction = (float)$opt['fraction'];
            } else {
                $fraction = $isCorrect ? 1.0 : 0.0;
            }

            $ans = new \stdClass();
            $ans->question = $qid;
            $ans->answer = (string)($opt['text'] ?? $opt['answer'] ?? '');
            $ans->answerformat = ($moodleQtype === 'numerical' || $moodleQtype === 'shortanswer') ? FORMAT_PLAIN : FORMAT_HTML;
            $ans->fraction = $fraction;
            $ans->feedback = (string)($opt['feedback'] ?? '');
            $ans->feedbackformat = FORMAT_HTML;
            $ansid = (int)$DB->insert_record('question_answers', $ans);

            // Store numerical tolerance metadata in mdl_question_numerical.
            if ($moodleQtype === 'numerical' && $dbman->table_exists('question_numerical')) {
                $optTolerance = (isset($opt['tolerance']) && is_numeric($opt['tolerance']))
                    ? (float)$opt['tolerance']
                    : $tolerance;
                $num = new \stdClass();
                $num->question = $qid;
                $num->answer = $ansid;
                $num->tolerance = (string)$optTolerance;
                $DB->insert_record('question_numerical', $num);
            }
        }

        // Upsert qtype_multichoice_options so Moodle 5 renders single vs MCMA properly.
        if ($moodleQtype === 'multichoice' && $dbman->table_exists('qtype_multichoice_options')) {
            $mcopt = $DB->get_record('qtype_multichoice_options', ['questionid' => $qid]);
            if ($mcopt) {
                $mcopt->single = $isMcma ? 0 : 1;
                $DB->update_record('qtype_multichoice_options', $mcopt);
            } else {
                $mcopt = new \stdClass();
                $mcopt->questionid = $qid;
                $mcopt->layout = 0;
                $mcopt->single = $isMcma ? 0 : 1;
                $mcopt->shuffleanswers = 1;
                $mcopt->correctfeedback = '';
                $mcopt->correctfeedbackformat = FORMAT_HTML;
                $mcopt->partiallycorrectfeedback = '';
                $mcopt->partiallycorrectfeedbackformat = FORMAT_HTML;
                $mcopt->incorrectfeedback = '';
                $mcopt->incorrectfeedbackformat = FORMAT_HTML;
                $mcopt->answernumbering = 'abc';
                $mcopt->shownumcorrect = 0;
                $mcopt->showstandardinstruction = 1;
                $DB->insert_record('qtype_multichoice_options', $mcopt);
            }
        }

        // Ensure question_numerical_options exists for numerical questions.
        if ($moodleQtype === 'numerical' && $dbman->table_exists('question_numerical_options')) {
            if (!$DB->record_exists('question_numerical_options', ['question' => $qid])) {
                $numopt = new \stdClass();
                $numopt->question = $qid;
                $numopt->showunits = 3; // Units not used at all.
                $numopt->unitsleft = 0;
                $numopt->unitgradingtype = 0;
                $numopt->unitpenalty = 0.1;
                $DB->insert_record('question_numerical_options', $numopt);
            }
        }

        return [
            'success' => true,
            'question_id' => $qid,
            'questionbankentry_id' => $qbeid,
            'category_id' => $categoryid,
            'version' => $version,
            'message' => "Soal {$code} berhasil disinkronkan ke Bank Soal Moodle 5.",
        ];
    }

    /**
     * Idempotently upsert a student's submitted exam attempt, violation logs, and Moodle Gradebook
     * scores pushed from Aksaventra CBT (supports offline-first recovery after Moodle downtime).
     */
    private static function upsert_attempt_result(array $data): array {
        global $DB, $CFG;

        $now = time();
        $dbman = $DB->get_manager();

        // 1. Resolve CBT instance by moodle_cbt_id or fallback by exam_title.
        $cbt = null;
        $cbtid = (int)($data['moodle_cbt_id'] ?? 0);
        if ($cbtid > 0) {
            $cbt = $DB->get_record('cbt', ['id' => $cbtid]);
        }
        if (!$cbt && !empty($data['exam_title'])) {
            $cbt = $DB->get_record('cbt', ['name' => trim((string)$data['exam_title'])], '*', IGNORE_MULTIPLE);
        }
        if (!$cbt) {
            return [
                'success' => false,
                'attempt_id' => 0,
                'message' => 'Ujian CBT tidak ditemukan di Moodle.',
            ];
        }

        // 2. Resolve Moodle user by moodle_user_id or fallback by username.
        $user = null;
        $userid = (int)($data['moodle_user_id'] ?? 0);
        if ($userid > 0) {
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        }
        if (!$user && !empty($data['username'])) {
            $uname = strtolower(trim((string)$data['username']));
            $user = $DB->get_record('user', ['username' => $uname, 'deleted' => 0], '*', IGNORE_MULTIPLE);
        }
        if (!$user) {
            return [
                'success' => false,
                'attempt_id' => 0,
                'message' => 'Peserta tidak ditemukan di Moodle.',
            ];
        }

        // 3. Normalize attempt fields safely for both MariaDB and PostgreSQL.
        $statusRaw = strtolower(trim((string)($data['status'] ?? 'submitted')));
        $statusMap = [
            'in_progress' => 'inprogress',
            'inprogress' => 'inprogress',
            'locked' => 'locked',
            'submitted' => 'submitted',
            'abandoned' => 'abandoned',
        ];
        $status = $statusMap[$statusRaw] ?? 'submitted';

        $timestart = max(0, (int)($data['timestart'] ?? $now));
        $timefinish = max(0, (int)($data['timefinish'] ?? ($status === 'submitted' ? $now : 0)));
        $extraTime = max(0, (int)($data['extra_time'] ?? 0));
        $strikeCount = max(0, (int)($data['strike_count'] ?? 0));
        $deviceHash = substr((string)($data['device_hash'] ?? ''), 0, 128);
        $ipAddress = substr((string)($data['ip_address'] ?? ''), 0, 45);
        $syncVersion = max(0, (int)($data['sync_version'] ?? 0));

        $questionOrderRaw = $data['question_order'] ?? [];
        $questionOrder = is_string($questionOrderRaw)
            ? $questionOrderRaw
            : (json_encode($questionOrderRaw) ?: '[]');

        $answersRaw = $data['answers_json'] ?? new \stdClass();
        $answersJson = is_string($answersRaw)
            ? $answersRaw
            : (json_encode($answersRaw) ?: '{}');

        $sumgrades = null;
        if (isset($data['sumgrades']) && is_numeric($data['sumgrades'])) {
            $sumgrades = max(0.0, min(99999.0, (float)$data['sumgrades']));
        }

        // 4. Idempotent upsert into {cbt_attempts}.
        $existing = null;
        $moodleAttemptId = (int)($data['moodle_attempt_id'] ?? 0);
        if ($moodleAttemptId > 0) {
            $candidate = $DB->get_record('cbt_attempts', ['id' => $moodleAttemptId]);
            if ($candidate && (int)$candidate->cbtid === (int)$cbt->id && (int)$candidate->userid === (int)$user->id) {
                $existing = $candidate;
            }
        }
        if (!$existing) {
            $existing = $DB->get_record_sql(
                'SELECT * FROM {cbt_attempts} WHERE cbtid = ? AND userid = ? ORDER BY id DESC',
                [(int)$cbt->id, (int)$user->id],
                IGNORE_MULTIPLE
            );
        }

        if ($existing) {
            $existing->status = $status;
            if ($timestart > 0) {
                $existing->timestart = $timestart;
            }
            if ($timefinish > 0) {
                $existing->timefinish = $timefinish;
            }
            $existing->extra_time = $extraTime;
            $existing->strike_count = max((int)$existing->strike_count, $strikeCount);
            if ($deviceHash !== '') {
                $existing->device_hash = $deviceHash;
            }
            if ($ipAddress !== '') {
                $existing->ip_address = $ipAddress;
            }
            $existing->question_order = $questionOrder;
            $existing->answers_json = $answersJson;
            $existing->sync_version = max((int)$existing->sync_version, $syncVersion);
            if ($sumgrades !== null) {
                $existing->sumgrades = $sumgrades;
            }
            $existing->timemodified = $now;
            $DB->update_record('cbt_attempts', $existing);
            $attemptId = (int)$existing->id;
        } else {
            $record = new \stdClass();
            $record->cbtid = (int)$cbt->id;
            $record->userid = (int)$user->id;
            $record->status = $status;
            $record->timestart = $timestart > 0 ? $timestart : $now;
            $record->timefinish = $timefinish;
            $record->extra_time = $extraTime;
            $record->strike_count = $strikeCount;
            $record->device_hash = $deviceHash;
            $record->ip_address = $ipAddress;
            $record->question_order = $questionOrder;
            $record->answers_json = $answersJson;
            $record->sync_version = $syncVersion;
            $record->sumgrades = $sumgrades;
            $record->timecreated = $timestart > 0 ? $timestart : $now;
            $record->timemodified = $now;
            $attemptId = (int)$DB->insert_record('cbt_attempts', $record);
        }

        // 5. Idempotently replay violation logs into {cbt_violation_logs}.
        $violationsInserted = 0;
        if (!empty($data['violation_logs']) && is_array($data['violation_logs']) && $dbman->table_exists('cbt_violation_logs')) {
            foreach ($data['violation_logs'] as $vlog) {
                if (!is_array($vlog)) {
                    continue;
                }
                $eventType = substr(strtoupper(trim((string)($vlog['event_type'] ?? 'UNKNOWN'))), 0, 50);
                if ($eventType === '') {
                    continue;
                }
                $vTime = max(0, (int)($vlog['timecreated'] ?? $now));
                $vDetailsRaw = $vlog['details'] ?? new \stdClass();
                $vDetails = is_string($vDetailsRaw)
                    ? $vDetailsRaw
                    : (json_encode($vDetailsRaw) ?: '{}');

                $alreadyLogged = $DB->record_exists('cbt_violation_logs', [
                    'attemptid' => $attemptId,
                    'event_type' => $eventType,
                    'timecreated' => $vTime,
                ]);
                if (!$alreadyLogged) {
                    $vrec = new \stdClass();
                    $vrec->attemptid = $attemptId;
                    $vrec->event_type = $eventType;
                    $vrec->details = $vDetails;
                    $vrec->timecreated = $vTime;
                    $DB->insert_record('cbt_violation_logs', $vrec);
                    $violationsInserted++;
                }
            }
        }

        // 6. Push score to central Moodle Gradebook (mod_cbt + linked native mod_quiz if mirrored).
        $gradeSynced = false;
        $quizGradeSynced = false;
        $gradeWarning = '';

        if ($status === 'submitted' && $sumgrades !== null) {
            try {
                require_once($CFG->dirroot . '/mod/cbt/lib.php');
                if (function_exists('cbt_update_grades')) {
                    cbt_update_grades($cbt, (int)$user->id);
                    $gradeSynced = true;
                }
            } catch (\Throwable $e) {
                $gradeWarning = 'cbt_gradebook: ' . $e->getMessage();
            }

            // Mirror grade into native Moodle Quiz gradebook when this CBT mirrors an mdl_quiz.
            $linkedQuizId = !empty($cbt->quizid) ? (int)$cbt->quizid : 0;
            if ($linkedQuizId > 0 && $dbman->table_exists('quiz') && $dbman->table_exists('quiz_grades')) {
                try {
                    $quiz = $DB->get_record('quiz', ['id' => $linkedQuizId]);
                    if ($quiz) {
                        $cbtMax = (isset($cbt->grade) && (float)$cbt->grade > 0) ? (float)$cbt->grade : 100.0;
                        $quizMax = (isset($quiz->grade) && (float)$quiz->grade > 0) ? (float)$quiz->grade : $cbtMax;
                        $scaledGrade = round(($sumgrades / $cbtMax) * $quizMax, 5);
                        $scaledGrade = max(0.0, min($quizMax, $scaledGrade));

                        $existingQg = $DB->get_record('quiz_grades', [
                            'quiz' => (int)$quiz->id,
                            'userid' => (int)$user->id,
                        ]);
                        if ($existingQg) {
                            $existingQg->grade = $scaledGrade;
                            $existingQg->timemodified = $timefinish > 0 ? $timefinish : $now;
                            $DB->update_record('quiz_grades', $existingQg);
                        } else {
                            $qg = new \stdClass();
                            $qg->quiz = (int)$quiz->id;
                            $qg->userid = (int)$user->id;
                            $qg->grade = $scaledGrade;
                            $qg->timemodified = $timefinish > 0 ? $timefinish : $now;
                            $DB->insert_record('quiz_grades', $qg);
                        }

                        require_once($CFG->libdir . '/gradelib.php');
                        $gradeObj = new \stdClass();
                        $gradeObj->userid = (int)$user->id;
                        $gradeObj->rawgrade = $scaledGrade;
                        $gradeObj->datesubmitted = $timefinish > 0 ? $timefinish : $now;
                        grade_update(
                            'mod/quiz',
                            (int)$quiz->course,
                            'mod',
                            'quiz',
                            (int)$quiz->id,
                            0,
                            [(int)$user->id => $gradeObj]
                        );
                        $quizGradeSynced = true;
                    }
                } catch (\Throwable $e) {
                    $gradeWarning .= ($gradeWarning !== '' ? '; ' : '') . 'quiz_gradebook: ' . $e->getMessage();
                }
            }
        }

        return [
            'success' => true,
            'attempt_id' => $attemptId,
            'cbt_id' => (int)$cbt->id,
            'user_id' => (int)$user->id,
            'grade_synced' => $gradeSynced,
            'quiz_grade_synced' => $quizGradeSynced,
            'violations_synced' => $violationsInserted,
            'warning' => $gradeWarning,
            'message' => "Hasil ujian peserta {$user->username} berhasil disinkronkan ke Moodle.",
        ];
    }

    /**
     * Delete or deactivate a Moodle entity pushed from Aksaventra CBT.
     */
    private static function delete_remote_entity(array $data): array {
        global $DB, $CFG;

        $entity = (string)($data['entity'] ?? '');
        $moodleid = (int)($data['moodle_id'] ?? 0);
        if ($moodleid <= 0) {
            return ['success' => false, 'message' => 'ID Moodle tidak valid'];
        }

        switch ($entity) {
            case 'cohort':
                require_once($CFG->dirroot . '/cohort/lib.php');
                $cohort = $DB->get_record('cohort', ['id' => $moodleid]);
                if ($cohort) {
                    cohort_delete_cohort($cohort);
                } else {
                    $DB->delete_records('cohort_members', ['cohortid' => $moodleid]);
                    $DB->delete_records('cohort', ['id' => $moodleid]);
                }
                return ['success' => true, 'message' => "Cohort #{$moodleid} dihapus dari Moodle."];

            case 'user':
                require_once($CFG->dirroot . '/user/lib.php');
                $user = $DB->get_record('user', ['id' => $moodleid, 'deleted' => 0]);
                if ($user) {
                    delete_user($user);
                }
                return ['success' => true, 'message' => "User #{$moodleid} dihapus dari Moodle."];

            case 'category':
                if ($moodleid > 0) {
                    require_once($CFG->dirroot . '/course/lib.php');
                    if (class_exists('\core_course_category')) {
                        $catObj = \core_course_category::get($moodleid, IGNORE_MISSING, true);
                        if ($catObj) {
                            $catObj->delete_full(false);
                        }
                    } else {
                        $DB->delete_records('course_categories', ['id' => $moodleid]);
                    }
                }
                return ['success' => true, 'message' => "Kategori #{$moodleid} dihapus dari Moodle."];

            case 'course':
                if ($moodleid > 1) {
                    require_once($CFG->libdir . '/moodlelib.php');
                    require_once($CFG->dirroot . '/course/lib.php');
                    $course = $DB->get_record('course', ['id' => $moodleid]);
                    if ($course) {
                        delete_course($course, false);
                        if (function_exists('fix_course_sortorder')) {
                            fix_course_sortorder();
                        }
                    }
                }
                return ['success' => true, 'message' => "Course #{$moodleid} dihapus dari Moodle."];

            case 'cbt':
                $DB->delete_records('cbt_roster', ['cbtid' => $moodleid]);
                $DB->delete_records('cbt', ['id' => $moodleid]);
                return ['success' => true, 'message' => "CBT #{$moodleid} dihapus dari Moodle."];

            case 'question':
                $dbman = $DB->get_manager();
                if ($dbman->table_exists('question_numerical')) {
                    $DB->delete_records('question_numerical', ['question' => $moodleid]);
                }
                if ($dbman->table_exists('question_numerical_options')) {
                    $DB->delete_records('question_numerical_options', ['question' => $moodleid]);
                }
                if ($dbman->table_exists('qtype_multichoice_options')) {
                    $DB->delete_records('qtype_multichoice_options', ['questionid' => $moodleid]);
                }
                $DB->delete_records('question_answers', ['question' => $moodleid]);
                if ($dbman->table_exists('question_versions')) {
                    $qvs = $DB->get_records('question_versions', ['questionid' => $moodleid]);
                    $DB->delete_records('question_versions', ['questionid' => $moodleid]);
                    if ($dbman->table_exists('question_bank_entries')) {
                        foreach ($qvs as $qv) {
                            if (!$DB->record_exists('question_versions', ['questionbankentryid' => $qv->questionbankentryid])) {
                                $DB->delete_records('question_bank_entries', ['id' => $qv->questionbankentryid]);
                            }
                        }
                    }
                }
                $DB->delete_records('question', ['id' => $moodleid]);
                return ['success' => true, 'message' => "Soal #{$moodleid} dihapus dari Moodle."];

            default:
                return ['success' => false, 'message' => 'Entitas delete tidak dikenal'];
        }
    }

    /**
     * Verify a Moodle user's credentials (including Site Administrators for whom /login/token.php refuses token creation)
     * and return their resolved CBT role (ADMIN, TEACHER, PROCTOR, STUDENT).
     */
    private static function verify_user_credentials(array $data): array {
        global $DB, $CFG;

        $username = strtolower(trim((string)($data['username'] ?? '')));
        $password = (string)($data['password'] ?? '');

        if ($username === '' || $password === '') {
            return ['valid' => false, 'message' => 'Username dan password wajib diisi.'];
        }

        $user = $DB->get_record('user', [
            'username' => $username,
            'deleted' => 0,
            'suspended' => 0,
        ]);

        if (!$user) {
            return ['valid' => false, 'message' => 'Pengguna tidak ditemukan di Moodle.'];
        }

        $passwordValid = false;
        if (function_exists('validate_internal_user_password')) {
            $passwordValid = validate_internal_user_password($user, $password);
        } else if (!empty($user->password)) {
            $passwordValid = password_verify($password, (string)$user->password);
        }

        if (!$passwordValid && function_exists('authenticate_user_login')) {
            $authed = authenticate_user_login($username, $password);
            if ($authed && !empty($authed->id)) {
                $passwordValid = true;
            }
        }

        if (!$passwordValid) {
            return ['valid' => false, 'message' => 'Kata sandi tidak cocok.'];
        }

        $uid = (int)$user->id;
        $role = 'STUDENT';

        $siteadminids = array_map('intval', array_map('trim', explode(',', (string)($CFG->siteadmins ?? ''))));
        if (in_array($uid, $siteadminids, true) || $username === 'admin' || (function_exists('is_siteadmin') && is_siteadmin($uid))) {
            $role = 'ADMIN';
        } else {
            try {
                $roles = $DB->get_records_sql(
                    "SELECT ra.id, r.shortname, r.archetype, ctx.contextlevel
                       FROM {role_assignments} ra
                       JOIN {role} r ON r.id = ra.roleid
                       JOIN {context} ctx ON ctx.id = ra.contextid
                      WHERE ra.userid = :userid",
                    ['userid' => $uid]
                );
                $hasTeacherRole = false;
                $hasSystemManager = false;
                $hasOtherManager = false;
                $hasProctor = false;
                foreach ($roles as $r) {
                    $short = strtolower(trim((string)$r->shortname));
                    $arch = strtolower(trim((string)($r->archetype ?? '')));
                    $ctxlevel = (int)$r->contextlevel;
                    if (in_array($short, ['coursecreator', 'editingteacher'], true)
                        || in_array($arch, ['coursecreator', 'editingteacher'], true)) {
                        $hasTeacherRole = true;
                    } else if ($short === 'manager' || $arch === 'manager') {
                        if ($ctxlevel === CONTEXT_SYSTEM) {
                            $hasSystemManager = true;
                        } else {
                            $hasOtherManager = true;
                        }
                    } else if ($short === 'teacher' || $arch === 'teacher') {
                        $hasProctor = true;
                    }
                }
                if ($hasTeacherRole) {
                    $role = 'TEACHER';
                } else if ($hasSystemManager) {
                    $role = 'ADMIN';
                } else if ($hasOtherManager) {
                    $role = 'TEACHER';
                } else if ($hasProctor) {
                    $role = 'PROCTOR';
                }
            } catch (\Throwable $e) {
                debugging('Role check skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $firstname = trim((string)($user->firstname ?? ''));
        $lastname = trim((string)($user->lastname ?? ''));
        if ($role === 'STUDENT') {
            $resolvedFullName = $firstname !== '' ? $firstname : ($lastname !== '' && $lastname !== '-' ? $lastname : (string)$user->username);
            $resolvedClassName = ($lastname !== '' && $lastname !== '-') ? $lastname : '';
        } else {
            $resolvedFullName = trim($firstname . ($lastname !== '' && $lastname !== '-' ? ' ' . $lastname : '')) ?: (string)$user->username;
            $resolvedClassName = '';
        }

        return [
            'valid' => true,
            'user_id' => $uid,
            'username' => (string)$user->username,
            'full_name' => $resolvedFullName,
            'class_name' => $resolvedClassName,
            'email' => (string)($user->email ?? ''),
            'role' => $role,
            'message' => 'Kredensial Moodle valid.',
        ];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Status'),
            'message' => new external_value(PARAM_TEXT, 'Message'),
            'record_id' => new external_value(PARAM_INT, 'Created/updated record ID', VALUE_OPTIONAL, 0),
            'data_json' => new external_value(PARAM_RAW, 'JSON-encoded sync payload'),
        ]);
    }
}
