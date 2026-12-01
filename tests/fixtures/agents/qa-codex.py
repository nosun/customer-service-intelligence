#!/usr/bin/env python3
"""Exercises the real Codex subprocess and scoped MCP contract; never invokes a model."""
import json, os, re, subprocess, sys, time, tomllib
args=sys.argv[1:]
if args==['--version']:
    print('codex-cli qa-fixture');sys.exit(0)
if 'CSI_QA_TEST_SECRET' in os.environ:
    sys.exit(11)
prompt=sys.stdin.read()
mode=args[args.index('--model')+1] if '--model' in args else 'valid'
if mode=='forbidden':
    print(json.dumps({'type':'item.started','item':{'type':'command_execution','command':'forbidden'}}),flush=True);sys.exit(0)
if mode=='timeout':time.sleep(4)
if mode=='rate_limited':
    print(json.dumps({'type':'error','message':'429 Too Many Requests'}),flush=True);time.sleep(4);sys.exit(3)
server=next(x for x in args if x.startswith('mcp_servers.csi_qa='))
cfg=tomllib.loads(server)['mcp_servers']['csi_qa'];phase=cfg['args'][-1]
p=subprocess.Popen([cfg['command'],*cfg['args']],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,env=dict(os.environ,**cfg['env']),text=True)
def call(tool,arguments={}):
    p.stdin.write(json.dumps({'jsonrpc':'2.0','id':1,'method':'tools/call','params':{'name':tool,'arguments':arguments}})+'\n');p.stdin.flush()
    reply=json.loads(p.stdout.readline())['result'];return json.loads(reply['content'][0]['text'])
if phase!='investigator':sys.exit(12)
case=call('read_case');refs=[case['evidence_ref']]
if mode!='operator_confirmed':
    product=call('read_product');policies=call('list_policies');refs.extend([product['evidence_ref'],policies['evidence_ref']])
    if policies['data']:
        pid=policies['data'][0]['id'];pol=call('read_policy',{'id':pid});refs.append(pol['evidence_ref'])
if mode=='optional_read_failure':
    missing=call('read_policy',{'id':999999})
    if missing['ok']:sys.exit(13)
p.stdin.close();p.wait(timeout=10)
case=case['data']
blocked=mode=='needs_confirmation'
result={'question_key':case['question_key'],'input_hash':case['input_hash'],'customer_language':'en',
        'answer_en':'Yes! We can make this dress with three-quarter-length sleeves. Please include this request in Order Notes.',
        'answer_localized':'','answer_zh':'可以制作七分袖，请在订单备注中说明。','intents':['request_add_sleeves'],
        'disposition':'needs_confirmation' if blocked else 'answerable','recommended_visible':True,'evidence_refs':refs,
        'confirmation_questions':['请确认该面料组合能否制作。'] if blocked else [],'technical_issues':[]}
if mode=='operator_confirmed' and not case['operator_guidance']:sys.exit(14)
if mode=='wrong_hash':result['input_hash']='0'*64
if mode=='fabricated':result['evidence_refs']=['invented-ref']
if mode=='internal_id':result['answer_en']+=' (Production policy 122.)'
if mode=='optional_read_failure':result['technical_issues']=['An unrelated optional policy lookup failed; the answer uses the confirmed policy already read.']
if mode=='technical_failure':
    result['disposition']='technical_failure'
    result['technical_issues']=['The essential current product source is unavailable.']
path=args[args.index('--output-last-message')+1]
with open(path,'w') as f:json.dump(result,f,ensure_ascii=False)
print(json.dumps({'type':'turn.completed','usage':{'input_tokens':50,'output_tokens':50}}))
