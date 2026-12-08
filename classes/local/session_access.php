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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_attendancejourneys\local;

/**
 * Read-only attendance queries for availability integrations.
 *
 * @package    mod_attendancejourneys
 * @copyright  2026 Michel Cardinal
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class session_access {
    /**
     * Returns a session belonging to the specified activity, or false.
     *
     * @param \cm_info $cm Source activity.
     * @param int $sessionid Session identifier.
     * @return \stdClass|false
     */
    public static function get_session(\cm_info $cm, int $sessionid): \stdClass|false {
        global $DB;

        if ($cm->modname !== 'attendancejourneys' || $cm->deletioninprogress || $sessionid <= 0) {
            return false;
        }
        return $DB->get_record('attendancejourneys_sessions', [
            'id' => $sessionid,
            'attendancejourneysid' => $cm->instance,
        ]);
    }

    /**
     * Whether the participant has officially recorded full presence.
     *
     * @param \cm_info $cm Source activity.
     * @param \stdClass $session Session obtained from get_session().
     * @param int $userid Participant being evaluated.
     * @return bool
     */
    public static function has_full_presence(\cm_info $cm, \stdClass $session, int $userid): bool {
        global $CFG, $DB;

        if (!empty($session->schedulepending)) {
            return false;
        }
        require_once($CFG->dirroot . '/mod/attendancejourneys/locallib.php');
        $context = \context_module::instance($cm->id);
        if (!is_enrolled($context, $userid, 'mod/attendancejourneys:canbelisted', true)) {
            return false;
        }
        if (!empty($session->journeyid)) {
            $journeys = attendancejourneys_get_user_active_journeys($context, (int) $cm->instance, $userid);
            // Closing a journey can deactivate its membership. Keep the recorded attendance usable.
            if (
                !isset($journeys[$session->journeyid]) &&
                !attendancejourneys_get_active_closure((int) $cm->instance, $userid, (int) $session->journeyid)
            ) {
                return false;
            }
        }
        if (!attendancejourneys_session_applies_to_user($session, $userid)) {
            return false;
        }
        $record = $DB->get_record('attendancejourneys_records', ['sessionid' => $session->id, 'userid' => $userid]);
        return $record && $record->status === 'present' && calculator::record_is_official($record);
    }

    /**
     * Lists selectable sessions for the current editor, respecting group boundaries.
     *
     * @param \cm_info $cm Source activity.
     * @return array Session identifiers and display labels.
     */
    public static function get_selectable_sessions(\cm_info $cm): array {
        global $CFG, $DB;

        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/attendancejourneys:viewreports', $context)) {
            return [];
        }
        require_once($CFG->dirroot . '/mod/attendancejourneys/locallib.php');
        $journeys = attendancejourneys_visible_journeys($context, (int) $cm->instance);
        $sessions = $DB->get_records('attendancejourneys_sessions', ['attendancejourneysid' => $cm->instance], 'sessiondate, id');
        $dateformat = get_string('strftimedatetimeshort', 'langconfig');
        $choices = [];
        foreach ($sessions as $session) {
            $journey = $journeys[$session->journeyid] ?? null;
            if (
                $session->cancelled || ($session->journeyid && (!$journey || !$journey->active)) ||
                !attendancejourneys_session_is_visible($cm->get_course_module_record(), $context, $session)
            ) {
                continue;
            }
            $date = empty($session->schedulepending) ? userdate($session->sessiondate, $dateformat) :
                get_string('sessiondatepending', 'attendancejourneys');
            $parts = [$session->name, $date];
            if ($journey) {
                $parts[] = $journey->name;
            }
            $parts[] = $cm->name;
            $label = format_string(implode(' · ', $parts), true, ['context' => $context]);
            $label = html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $choices[] = ['cm' => (int) $cm->id, 'session' => (int) $session->id, 'label' => $label];
        }
        return $choices;
    }
}
