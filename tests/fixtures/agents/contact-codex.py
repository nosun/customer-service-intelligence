#!/usr/bin/env python3
"""Codex process double: exercises the real stdio MCP, never a model/network."""
import json
import re
import subprocess
import sys
import tomllib

args = sys.argv[1:]
if args == ['--version']:
    print('codex-cli fixture')
    sys.exit(0)
import os
if 'CSI_INVESTIGATION_TEST_SECRET' in os.environ:
    raise RuntimeError('Unrelated application environment leaked into the model process')
prompt = sys.stdin.read()
mode = args[args.index('--model') + 1] if '--model' in args else 'valid'
if mode == 'exit':
    print('fixture-provider-secret', file=sys.stderr)
    sys.exit(3)
if mode == 'timeout':
    import time
    time.sleep(5)
if mode == 'forbidden':
    print(json.dumps({'type': 'item.started', 'item': {'type': 'command_execution', 'command': 'forbidden'}}), flush=True)
    sys.exit(0)
if mode == 'rate_limited':
    print(json.dumps({'type': 'error', 'message': 'Reconnecting... 1/5 (429 Too Many Requests)'}), flush=True)
    import time
    time.sleep(5)
    sys.exit(3)
server = next(x for x in args if x.startswith('mcp_servers.csi_case='))
cfg = tomllib.loads(server)['mcp_servers']['csi_case']
env = dict(os.environ, **cfg['env'])
p = subprocess.Popen([cfg['command'], *cfg['args']], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, env=env, text=True)

def call(method, params=None):
    call.i += 1
    p.stdin.write(json.dumps({'jsonrpc': '2.0', 'id': call.i, 'method': method, 'params': params or {}}) + '\n')
    p.stdin.flush()
    result = json.loads(p.stdout.readline())
    if 'error' in result:
        raise RuntimeError('MCP rejected request')
    return result['result']

call.i = 0
call('initialize')
call('tools/list')
data = {}
refs = []
for name in ['read_case', 'read_conversation', 'read_order', 'read_contact', 'read_policy', 'read_capabilities']:
    if mode == 'missing_tool' and name == 'read_capabilities':
        continue
    result = json.loads(call('tools/call', {'name': name, 'arguments': {}})['content'][0]['text'])
    if result['status'] != 'ok':
        raise RuntimeError('MCP fixture read failed')
    data[name] = result['data']
    refs.append(result['evidence_ref'])
p.stdin.close()
p.wait(timeout=10)
case_key = data['read_case']['scope']['case_key']
if cfg['args'][-1] == 'reviewer':
    digest = re.search(r'PLAN_SHA256: ([a-f0-9]+)', prompt)[1]
    checks = ['investigation_complete', 'latest_intent', 'item_mapping', 'policy_scope', 'reply_truthful', 'friendly_tone',
              'language_equivalence', 'requirement_complete', 'action_dependencies', 'financial_followup']
    blocked = mode == 'blocked' or (mode == 'review_repair' and '-revision' not in args[args.index('--output-last-message') + 1])
    result = {'case_key': case_key, 'plan_sha256': digest if mode != 'wrong_hash' else '0' * 64,
              'approved': not blocked, 'checks': {k: not blocked for k in checks},
              'issues': ['fixture blocked'] if blocked else []}
    if mode == 'evidence_block':
        result['approved'] = False
        result['checks']['investigation_complete'] = False
        result['issues'] = ['当前规格证据不可用，需人工补证。']
else:
    items = data['read_order']['snapshot']['items']
    result = {'schema_version': 'multi_dress.followup.plan.v1', 'case_key': case_key, 'branch': 'keep_all',
              'summary_zh': '客户明确原样保留两件。',
              'customer_decisions': [{'item_id': x['id'], 'decision': 'keep', 'color': x['color'], 'size': x['size'],
                                      'quantity': x['quantity'], 'evidence_refs': [refs[1], refs[2]]} for x in items],
              'superseded_requests': [], 'unresolved_questions': [], 'requires_human_review': True, 'human_review_reasons': [],
              'customer_requirement_zh': '保留并制作两件，颜色和尺码不变。', 'internal_note_zh': '拟处理，尚未执行。',
              'reply': {'mode': 'reply', 'subject': 'Re: Important Update About Your Order',
                        'body_en': 'Thank you for confirming! We have noted your choice. Warm regards, Alex', 'body_zh': '谢谢确认！已记录您的选择。Alex'},
              'refund_followup': {'needed': False, 'status': 'not_applicable', 'note_zh': ''},
              'proposed_actions': [
                  {'id': 'requirement', 'type': 'write_requirement', 'item_id': None, 'description_zh': '写入并核实最终要求', 'depends_on': []},
                  {'id': 'reply', 'type': 'send_reply', 'item_id': None, 'description_zh': '发送并核实sent', 'depends_on': ['requirement']},
                  {'id': 'done', 'type': 'complete_contact', 'item_id': None, 'description_zh': '完成并回查', 'depends_on': ['reply']},
                  {'id': 'release', 'type': 'release', 'item_id': None, 'description_zh': '重查新消息和阻断，放行回查', 'depends_on': ['done']}],
              'evidence_refs': refs, 'missing_evidence': []}
    if mode == 'fabricated':
        result['customer_decisions'][0]['evidence_refs'] = ['invented']
    if mode == 'missing_requirement':
        result['customer_requirement_zh'] = ''
    if mode == 'repair_once' and '-revision' not in args[args.index('--output-last-message') + 1]:
        result['customer_requirement_zh'] = ''
    if mode == 'extra':
        result['send_now'] = True
    if mode == 'bad_dependencies':
        result['proposed_actions'][-1]['depends_on'] = []
    if mode in ('missing_evidence', 'evidence_block'):
        result['missing_evidence'] = ['关联工单状态仍有待核查。']
with open(args[args.index('--output-last-message') + 1], 'w') as f:
    json.dump(result, f)
print(json.dumps({'type': 'thread.started', 'thread_id': 'fixture-thread'}))
print(json.dumps({'type': 'turn.completed', 'usage': {'input_tokens': 0, 'output_tokens': 0}}))
