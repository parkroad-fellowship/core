<?php

namespace App\Enums;

/**
 * The `type` of a stored notification and of its FCM push payload.
 *
 * Case names follow the notification classes; the values are the strings the shipped apps
 * already understand. Change a value only together with an app release.
 */
enum PRFNotificationType: string
{
    case MISSION_APPROVED = 'new_mission';
    case MISSION_CANCELLED = 'cancelled_mission';
    case MISSION_POSTPONED = 'postponed_mission';
    case MISSION_SERVICED = 'mission_thank_you';
    case MISSION_WHATSAPP_GROUP_LINKED = 'mission_whatsapp_group_created';
    case MISSION_WRAPPED_READY = 'mission_wrapped_ready';
    case MISSION_DAY_NUDGE = 'mission_day_nudge';
    case MISSION_FOLLOW_UP = 'mission_follow_up';
    case MISSION_SCHEDULE_REMINDER = 'mission_schedule_reminder';
    case MISSION_MORNING_DIGEST = 'mission_morning_digest';
    case MISSION_SUBSCRIPTION_STATUS_CHANGED = 'mission_subscription';
    case ACCOUNTING_EVENT_CREATED = 'new_requisition';
    case REQUISITION_APPROVED = 'requisition_approved';
    case REQUISITION_REJECTED = 'requisition_rejected';
    case REQUISITION_RECALLED = 'requisition_recalled';
    case REQUISITION_REVIEW_REQUESTED = 'requisition_review_requested';
    case PRF_EVENT_ANNOUNCED = 'new_event';
    case EVENT_SUBSCRIPTION_CREATED = 'new_event_subscription';
    case STUDENT_ENQUIRY_REPLY_CREATED = 'student_enquiry_reply';
    case SESSION_ADDED = 'session_added';
    case SESSIONS_FILLED_BY_AI = 'sessions_filled_by_ai';
    case COURSEWORK_MISSING = 'coursework_missing';
    case SUBSCRIPTION_EXEMPTED = 'subscription_exempted';
    case HELD_APPLICATION_CLEARED = 'held_application_cleared';
    case REQUISITION_PAID_OUT = 'requisition_paid_out';
    case ACCOUNTING_EVENT_FINANCIALS_READY = 'accounting_event_financials_ready';
    case FINANCIAL_REPORT_READY = 'financial_report_ready';
    case FINANCIAL_REPORT_FAILED = 'financial_report_failed';
    case LEDGER_ENTRY_RECEIPTED = 'ledger_entry_receipted';
    case LEDGER_IMPORT_COMPLETED = 'ledger_import_completed';
    case MEMBER_CREDENTIALS_ISSUED = 'member_credentials_issued';
    case MEMBER_SIGN_IN_INVITED = 'member_sign_in_invited';
    case MISSION_EXECUTIVE_SUMMARIES = 'mission_executive_summaries';
    case MISSION_GROUND_SUGGESTION_RECEIVED = 'mission_ground_suggestion_received';
    case MISSION_SUBSCRIPTION_RECEIVED = 'mission_subscription_received';
    case PLEDGE_DUE = 'pledge_due';
    case PRAYER_REQUEST_RECEIVED = 'prayer_request_received';
    case TENANT_PROVISIONED = 'tenant_provisioned';
    case STUDENT_ENQUIRY_CREATED = 'student_enquiry';
}
