#!/usr/bin/env python3
"""Read ONLY inference settings, never MCPs, hooks, rules or credentials.

Output is consumed privately by PHP, never echoed to the operator. A configured
credential helper specification is passed through; the helper is not invoked here.
"""
import json
import os
from pathlib import Path
import tomllib

root = Path(os.environ.get('CODEX_HOME', str(Path.home() / '.codex')))
path = root / 'config.toml'
config = tomllib.loads(path.read_text()) if path.exists() else {}
result = {key: config[key] for key in ('model', 'model_reasoning_effort', 'model_provider') if key in config}
provider = config.get('model_provider')
if provider and provider != 'openai':
    original = config.get('model_providers', {}).get(provider, {})
    allowed = ('name', 'base_url', 'wire_api', 'requires_openai_auth', 'env_key', 'auth')
    selected = {k: original[k] for k in allowed if k in original}
    if 'auth' in selected:
        auth = selected['auth']
        if not isinstance(auth, dict) or set(auth) - {'command', 'args', 'timeout_ms', 'refresh_interval_ms'}:
            raise ValueError('Unsupported provider auth; configure the worker explicitly.')
    result['model_providers'] = {provider: selected}
print(json.dumps(result))
