#!/usr/bin/env python3
"""Disposable design probe; no application bootstrap, credentials, network or subprocess.

This exercises a proposed state machine using recorded, redacted order facts and
explicitly synthetic communication events. It is not the production executor or
a test of a real n8n/model workflow. All effects are in-memory objects.
"""

import argparse
from dataclasses import dataclass, field
from datetime import datetime, timedelta
import hashlib
import json
from pathlib import Path


@dataclass
class Round:
    key: str
    state: str = "new"
    sent_at: datetime | None = None
    wait_until: datetime | None = None
    note_state: str = "not_due"
    note: str = ""
    gmail_id: str | None = None
    events: list = field(default_factory=list)


class FakeTransport:
    """Only an in-memory journal; no real client exists in this module."""

    def __init__(self):
        self.calls = []

    def send(self, outcome):
        self.calls.append({"kind": "mock_gmail_send", "outcome": outcome})
        return {"id": "MOCK-gmail-ebd1295", "labels": ["SENT"]}

    def append_note(self, existing, marker):
        self.calls.append({"kind": "mock_console_note"})
        return existing if marker in existing else existing + ("\n" if existing else "") + marker

    def confirm_timeout(self):
        self.calls.append({"kind": "mock_timeout_confirm"})
        return {"target_blocker_removed": True, "order_state_changed": False, "auto_assigned": False}


def dress_count(order):
    return sum(i["quantity"] for i in order["items"] if i["type"] == "dress" and i["status"] == 1)


def candidate(order, contact, evidence):
    if evidence.get("console_key") != "seawave":
        return "manual:terminal_not_allowed"
    if contact.get("released") or order["status"]["order_status"] != 0:
        return "skip:already_handled"
    if order["status"]["payment_status"] != 1 or order["status"]["shipping_status"] != 0:
        return "skip:order_not_eligible"
    if dress_count(order) < 2:
        return "manual:scope_changed"
    if contact.get("human_contact_evidence") or evidence.get("prior_contact"):
        return "manual:human_contact_in_progress"
    if not evidence.get("complete_communication_history"):
        return "manual:communication_history_incomplete"
    if evidence.get("intent_complete"):
        return "no_email_needed:intent_already_known"
    return "prepare_first_email"


def render(fixture):
    order, mail = fixture["historical"], fixture["mail"]
    lines = [f"Item {i['item_code']} — Color: {i['color']}, Size: {i['size']}, Quantity: {i['quantity']}"
             for i in order["items"] if i["type"] == "dress" and i["status"] == 1]
    subject = f"Please confirm the dresses in your order {order['order_number']}"
    body = "\n".join([
        "Hi there,", "", f"Thank you for your order with {mail['brand']}. Your order is currently on hold",
        "while we confirm your selection. Please reply to this email within 48 hours",
        "to let us know which dresses you would like to keep.", "",
        "Your order includes the following dresses:", "", *lines, "",
        "Our return policy does not support ordering multiple dresses with the",
        "intention of keeping only one and returning the rest. Any return request",
        "remains subject to the conditions and exclusions in our return policy:",
        mail["policy_url"], "",
        "Are these dresses for different people or occasions, or are you planning",
        "to compare styles or sizes after they arrive?", "",
        "Please reply to let us know your plans:", "",
        "- If you plan to keep both dresses, please confirm this.",
        "- If you would like to keep only one, please identify the item.",
        "- If you are still deciding on a style or size, let us know what you are",
        "  unsure about so our team can help you review the options before production.", "",
        "Best regards,", f"{mail['brand']} Customer Service", "",
    ])
    return {"subject": subject, "body": body, "to": mail["preview_recipient"],
            "from_account": mail["expected_account"], "remote_draft_created": False}


def review(fixture, draft, *, reviewer_approved=True):
    violations = []
    for item in fixture["historical"]["items"]:
        for value in [item["item_code"], f"Color: {item['color']}", f"Size: {item['size']}", f"Quantity: {item['quantity']}"]:
            if value not in draft["body"]:
                violations.append("missing_item_fact:" + value)
    for required in ["on hold", "within 48 hours", fixture["mail"]["policy_url"]]:
        if required not in draft["body"]:
            violations.append("missing_required_copy:" + required)
    for forbidden in ["automatically enter production", "silence means consent", "cancel the others", "Mia Anderson"]:
        if forbidden in draft["body"]:
            violations.append("forbidden_copy:" + forbidden)
    if not reviewer_approved:
        violations.append("synthetic_independent_review_rejected")
    digest = hashlib.sha256(json.dumps(draft, sort_keys=True).encode()).hexdigest()
    return {"approved": not violations, "content_hash": digest, "violations": violations,
            "reviewer_kind": "fixed_test_fixture_not_real_independent_AI"}


def send(round_, transport, now, draft_review, *, account_matches=True, source_unchanged=True, outcome="sent"):
    if round_.state in {"sent", "send_unknown", "sending"}:
        return "skip:existing_send_intent"
    if not draft_review["approved"] or not account_matches or not source_unchanged:
        round_.state = "manual"
        return "manual:send_preconditions_failed"
    round_.state = "sending"
    round_.events.append({"type": "send_intent_persisted", "at": now.isoformat()})
    receipt = transport.send(outcome)
    if outcome == "unknown":
        round_.state = "send_unknown"
        return "send_unknown:reconcile_only"
    round_.state, round_.gmail_id = "sent", receipt["id"]
    round_.sent_at, round_.wait_until = now, now + timedelta(hours=48)
    round_.note_state = "pending"
    round_.events.append({"type": "mock_sent_verified", "at": now.isoformat()})
    return "sent:waiting_48h"


def note(round_, transport, *, fail=False):
    if fail:
        round_.note_state = "failed"
        return "note_failed:retry_note_only"
    marker = f"[nosun-agent][{round_.key}] 模拟首信已发送并回查，等待48小时确认。"
    round_.note = transport.append_note(round_.note, marker)
    round_.note_state = "recorded"
    return "note_recorded"


def reconcile(round_, *, found, actual_sent_at):
    if round_.state != "send_unknown":
        return "skip:not_unknown"
    if not found:
        return "send_unknown:no_resend"
    round_.state, round_.gmail_id = "sent", "MOCK-reconciled-gmail-ebd1295"
    round_.sent_at, round_.wait_until = actual_sent_at, actual_sent_at + timedelta(hours=48)
    round_.note_state = "pending"
    return "reconciled:sent"


def timeout(round_, now, facts):
    if round_.state != "sent" or round_.sent_at is None:
        return "held:send_not_verified"
    if facts.get("reply_seen"):
        return "human_handoff:reply_seen"
    if now < round_.wait_until:
        return "waiting:not_due"
    if facts["original_count"] >= 3:
        return "held:original_three_or_more"
    if facts["original_count"] != 2 or facts["current_count"] != 2 or not facts["scope_unchanged"]:
        return "held:item_scope_changed"
    for key, reason in [
        ("trigger_verified", "original_trigger_unproven"),
        ("reads_complete", "communication_read_incomplete"),
        ("reads_fresh", "communication_read_stale"),
        ("identity_unique", "communication_identity_ambiguous"),
        ("no_human_hold", "human_takeover"),
        ("no_other_blockers", "other_blockers"),
        ("order_eligible", "order_not_eligible"),
        ("no_delivery_failure", "delivery_failure"),
        ("execution_contract_ready", "source_execution_contract_missing"),
    ]:
        if not facts[key]:
            return "held:" + reason
    if round_.note_state != "recorded":
        return "held:console_note_not_recorded"
    if not facts["human_authorization"]:
        return "preview_ready:await_human_authorization"
    return "mock_timeout_authorized"


def run(fixture):
    results = []
    origin = datetime.fromisoformat(fixture["synthetic_clock_origin"].replace("Z", "+00:00"))
    complete = {"console_key": "seawave", "complete_communication_history": True}
    draft = render(fixture)
    checked = review(fixture, draft)
    facts = {"original_count": 2, "current_count": 2, "scope_unchanged": True,
             "trigger_verified": True, "reads_complete": True, "reads_fresh": True,
             "identity_unique": True, "no_human_hold": True, "no_other_blockers": True,
             "order_eligible": True, "no_delivery_failure": True, "reply_seen": False,
             "execution_contract_ready": True, "human_authorization": False}

    def check(name, actual, expected, synthetic=True):
        assert actual == expected, f"{name}: {actual!r} != {expected!r}"
        results.append({"case": name, "outcome": actual, "passed": True, "synthetic": synthetic})

    def fresh():
        return Round("SIM-seawave-36-188301-first-round"), FakeTransport()

    def waiting():
        r, t = fresh()
        send(r, t, origin, checked)
        note(r, t)
        return r, t

    check("current_handled_order", candidate(fixture["current"], fixture["current_contact"], complete), "skip:already_handled", False)
    check("historical_real_evidence_is_incomplete", candidate(fixture["historical"], {}, {**complete, "complete_communication_history": False}), "manual:communication_history_incomplete", False)
    check("historical_with_synthetic_clean_baseline", candidate(fixture["historical"], {}, complete), "prepare_first_email")
    check("historical_with_human_contact", candidate(fixture["historical"], {"human_contact_evidence": True}, complete), "manual:human_contact_in_progress")
    check("intent_already_known", candidate(fixture["historical"], {}, {**complete, "intent_complete": True}), "no_email_needed:intent_already_known")
    check("mydorris_rejected", candidate(fixture["historical"], {}, {**complete, "console_key": "mydorris"}), "manual:terminal_not_allowed")
    check("draft_checks", checked["approved"], True)

    r, t = fresh()
    check("mock_first_send", send(r, t, origin, checked), "sent:waiting_48h")
    first_due = r.wait_until
    note(r, t, fail=True)
    check("note_failure_blocks_timeout", timeout(r, first_due, facts), "held:console_note_not_recorded")
    check("retry_note_only", note(r, t), "note_recorded")
    check("repeat_send_is_suppressed", send(r, t, origin + timedelta(hours=2), checked), "skip:existing_send_intent")
    check("repeat_note_preserves_original", note(r, t), "note_recorded")
    check("send_call_count_after_retries", sum(c["kind"] == "mock_gmail_send" for c in t.calls), 1)
    check("deadline_is_not_reset", r.wait_until, first_due)
    check("before_48h", timeout(r, first_due - timedelta(seconds=1), facts), "waiting:not_due")
    check("two_dress_no_reply_waits_for_authorization", timeout(r, first_due, facts), "preview_ready:await_human_authorization")

    branch_cases = [
        ("relevant_reply", {"reply_seen": True}, "human_handoff:reply_seen"),
        ("incomplete_reply_still_stops_timeout", {"reply_seen": True, "reply_text": "Yes"}, "human_handoff:reply_seen"),
        ("reply_after_deadline_before_action", {"reply_seen": True}, "human_handoff:reply_seen"),
        ("original_trigger_unproven", {"trigger_verified": False}, "held:original_trigger_unproven"),
        ("three_dress_no_reply", {"original_count": 3, "current_count": 3}, "held:original_three_or_more"),
        ("three_reduced_to_two", {"original_count": 3, "current_count": 2}, "held:original_three_or_more"),
        ("item_changes", {"scope_unchanged": False}, "held:item_scope_changed"),
        ("other_eta_or_comment_blocker", {"no_other_blockers": False}, "held:other_blockers"),
        ("human_takeover", {"no_human_hold": False}, "held:human_takeover"),
        ("incomplete_inbox", {"reads_complete": False}, "held:communication_read_incomplete"),
        ("stale_inbox", {"reads_fresh": False}, "held:communication_read_stale"),
        ("ambiguous_customer_multiple_orders", {"identity_unique": False}, "held:communication_identity_ambiguous"),
        ("associated_delivery_failure", {"no_delivery_failure": False}, "held:delivery_failure"),
        ("source_progression_contract_missing", {"execution_contract_ready": False}, "held:source_execution_contract_missing"),
    ]
    for name, changes, expected in branch_cases:
        check(name, timeout(r, first_due + timedelta(minutes=1), {**facts, **changes}), expected)

    check("two_dress_mock_authorized_timeout", timeout(r, first_due, {**facts, "human_authorization": True}), "mock_timeout_authorized")
    release_receipt = t.confirm_timeout()
    check("release_is_not_production", release_receipt, {"target_blocker_removed": True, "order_state_changed": False, "auto_assigned": False})

    unknown, unknown_transport = fresh()
    check("send_timeout_is_unknown", send(unknown, unknown_transport, origin, checked, outcome="unknown"), "send_unknown:reconcile_only")
    check("unknown_has_no_timer", unknown.wait_until, None)
    check("unknown_prevents_resend", send(unknown, unknown_transport, origin, checked), "skip:existing_send_intent")
    check("not_found_does_not_prove_unsent", reconcile(unknown, found=False, actual_sent_at=origin), "send_unknown:no_resend")
    check("reconcile_found", reconcile(unknown, found=True, actual_sent_at=origin), "reconciled:sent")
    check("reconcile_uses_actual_sent_time", unknown.wait_until, first_due)
    check("unknown_send_attempt_count", sum(c["kind"] == "mock_gmail_send" for c in unknown_transport.calls), 1)

    for name, args in [("review_failure", {"draft_review": review(fixture, draft, reviewer_approved=False)}),
                       ("wrong_mailbox", {"account_matches": False}),
                       ("changed_facts_after_review", {"source_unchanged": False})]:
        blocked, bt = fresh()
        params = {"draft_review": checked, **args}
        check(name, send(blocked, bt, origin, **params), "manual:send_preconditions_failed")
        check(name + "_no_send_call", len(bt.calls), 0)

    check("human_note_is_preserved", t.append_note("同事原有备注", "[nosun-agent][SIM] 模拟记录").startswith("同事原有备注\n"), True)
    check("cross_site_identity_is_unique", ("seawave", 36, 188301, "first_round") != ("seawave", 1, 188301, "first_round"), True)
    return {"mode": "offline_design_simulation", "fixture_schema": fixture["schema_version"],
            "assertions_passed": len(results), "real_email_send_calls": 0,
            "real_console_write_calls": 0, "real_n8n_executions": 0,
            "real_remote_drafts_created": 0, "review_kind": checked["reviewer_kind"],
            "synthetic_sent_at": origin.isoformat(), "synthetic_wait_until": first_due.isoformat(),
            "cases": results, "draft": draft, "draft_review": checked,
            "example_mock_effect_journal": t.calls,
            "real_handled_outcome": fixture["current_contact"]["customer_requirement_summary"],
            "limits": ["No production application code exercised", "No real model or n8n workflow executed",
                       "Communication completeness and timeout prerequisites are synthetic branch inputs",
                       "Current handled order must not be contacted again"]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--fixture", type=Path, required=True)
    parser.add_argument("--output-dir", type=Path, required=True)
    args = parser.parse_args()
    raw = args.fixture.read_bytes()
    report = run(json.loads(raw))
    report["fixture_sha256"] = hashlib.sha256(raw).hexdigest()
    args.output_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
    for name, content in [
        ("result.json", json.dumps(report, ensure_ascii=False, indent=2, default=lambda d: d.isoformat()) + "\n"),
        ("email-preview.txt", "OFFLINE PREVIEW ONLY; NOT SENT\nTo: " + report["draft"]["to"] +
         "\nAccount: " + report["draft"]["from_account"] + "\nSubject: " + report["draft"]["subject"] + "\n\n" + report["draft"]["body"]),
    ]:
        path = args.output_dir / name
        path.write_text(content)
        path.chmod(0o600)
    print(json.dumps({k: report[k] for k in ["mode", "assertions_passed", "real_email_send_calls", "real_console_write_calls", "real_n8n_executions", "fixture_sha256"]}))


if __name__ == "__main__":
    main()
