#!/usr/bin/env python3
"""Protocol double, not a model. Uses the real bounded PHP MCP to inspect evidence."""
import json
import os
import re
import subprocess
import sys
import tomllib

args = sys.argv[1:]
if args == ['--version']:
    print('codex-cli first-contact-fixture')
    sys.exit(0)
prompt = sys.stdin.read()
mode = args[args.index('--model') + 1] if '--model' in args else 'valid'
if mode == 'exit':
    sys.exit(3)
if mode == 'forbidden':
    print(json.dumps({'type': 'item.started', 'item': {'type': 'command_execution'}}))
    sys.exit(0)
cfg = tomllib.loads(next(x for x in args if x.startswith('mcp_servers.csi_case=')))['mcp_servers']['csi_case']
p = subprocess.Popen([cfg['command'], *cfg['args']], stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                     stderr=subprocess.DEVNULL, env=dict(os.environ, **cfg['env']), text=True)
data, refs = {}, []
for index, name in enumerate(['read_case', 'read_order', 'read_contact', 'read_conversation', 'read_policy', 'read_capabilities']):
    if mode == 'missing_tool' and name == 'read_capabilities':
        continue
    p.stdin.write(json.dumps({'jsonrpc': '2.0', 'id': index + 1, 'method': 'tools/call',
                             'params': {'name': name, 'arguments': {}}}) + '\n')
    p.stdin.flush()
    response = json.loads(p.stdout.readline())
    result = json.loads(response['result']['content'][0]['text'])
    assert result['status'] == 'ok'
    data[name] = result['data']
    refs.append(result['evidence_ref'])
p.stdin.close()
p.wait(timeout=10)
case = data['read_case']
context = data['read_policy']['context']
if cfg['args'][-1] == 'reviewer':
    result = {'case_key': case['scope']['case_key'], 'draft_sha256': re.search(r'PLAN_SHA256: ([a-f0-9]+)', prompt)[1],
              'approved': mode != 'blocked', 'checks': {k: mode != 'blocked' for k in data['read_policy']['review_checks']},
              'issues': ['Rejected fixture'] if mode == 'blocked' else []}
    if mode == 'wrong_hash':
        result['draft_sha256'] = '0' * 64
else:
    scenario = case['scenario']
    questions = {
        'identical_custom_quantity': 'Were both matching custom dresses intentional, or was an extra added by accident?',
        'identical_standard_quantity': 'Did you intend to order this quantity?',
        'different_styles_same_size': 'Would you like to keep all the styles, or would you like help choosing?',
        'same_style_different_sizes': 'Are these sizes for different people, or would you like sizing help?',
        'different_custom_measurements': 'Are these different measurements for different people?',
    }
    body = (f"Hi {context['first_name']},\n\nThank you for choosing {context['brand']}! "
            f"We are checking order {context['order_number']}.\n\n{scenario['item_block']}\n\n"
            f"{questions.get(scenario['branch'], 'Which items and quantities would you like to keep?')} "
            "Your order is temporarily on hold. Please reply within 48 hours.\n\n"
            f"Warm regards,\nAlex\nCustomer Service\n{context['brand']}\n")
    if 'customer_date_before_eta' in context['sources']:
        body += (f"Your event date is {context['event_date_display']} and the ETA is {context['eta_display']}. "
                 "We cannot guarantee arrival by your event. You may continue on the current ETA or cancel for a full refund.")
    result = {'case_key': case['scope']['case_key'], 'scenario': scenario['branch'],
              'rationale_zh': scenario['focus_zh'], 'questions_zh': ['请确认数量及保留计划。'],
              'body_en': body, 'body_zh': '您好，感谢您的订单。订单已暂停，请48小时内回复。Alex',
              'evidence_refs': refs, 'requires_human_review': mode == 'human',
              'human_review_reasons': ['缺少证据'] if mode == 'human' else []}
    if mode == 'fabricated':
        result['evidence_refs'] = ['invented']
    if mode == 'hidden_timeout':
        result['body_en'] += 'We will automatically start production.'
    if mode == 'wrong_item':
        result['body_en'] = result['body_en'].replace('TEST-A', 'INVENTED')
    if mode == 'extra':
        result['send_now'] = True
with open(args[args.index('--output-last-message') + 1], 'w') as f:
    json.dump(result, f)
print(json.dumps({'type': 'turn.completed', 'usage': {}}))
