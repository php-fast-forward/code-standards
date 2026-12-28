import base64
import hashlib
import io
import json
import os
import re
import sys
import tempfile
import textwrap
import unittest
from pathlib import Path
from unittest.mock import patch

workflow = Path(sys.argv[1]).read_text()
match = re.search(r"          python3 - <<'PYCODE'\n(.*?)          PYCODE", workflow, re.S)
if match is None:
    raise RuntimeError('Expected the real workflow guard')
CODE = textwrap.dedent(match.group(1))

class PilotTests(unittest.TestCase):
 def run_guard(self,root,blocked=False,renamed=False,stale=False,invalid=False):
  called=[];manifest=b'{"sources":[{"from":"dir","path":"resources/skills"},{"from":"github","package":"php-fast-forward/changelog","ref":"^0.7.1"}]}'
  base='a'*40
  def request(req,timeout):
   self.assertEqual('GET',req.get_method());self.assertTrue(req.full_url.startswith('https://api.github.com/repos/php-fast-forward/code-standards/'));called.append(req.full_url)
   if '/git/ref/' in req.full_url:data={'object':{'sha':'b'*40 if stale else base}}
   elif '/contents/' in req.full_url:
    self.assertIn('ref='+base,req.full_url);data={'type':'file','encoding':'base64','content':base64.b64encode(b'bad json' if invalid else manifest).decode()}
   elif '/files?' in req.full_url:data=[{'filename':'elsewhere.json','previous_filename':'skills.json'}] if renamed else [{'filename':'skills.json'}]
   elif '/pulls?' in req.full_url:data=[{'number':132}] if blocked or renamed else []
   else:self.fail('Unexpected endpoint')
   return io.BytesIO(json.dumps(data).encode())
  env={'QUALIFIED_BASE':base,'SKILLS_READ_TOKEN':'synthetic-only','GITHUB_OUTPUT':str(root/'output'),'GITHUB_STEP_SUMMARY':str(root/'summary'),'GITHUB_WORKSPACE':str(root),'RUNNER_TEMP':str(root)}
  with patch.dict(os.environ,env),patch('urllib.request.urlopen',request):
   exec(compile(CODE,'workflow-guard','exec'),{})
  return manifest,called
 def test_snapshot_written_unchanged(self):
  with tempfile.TemporaryDirectory() as tmp:
   p=Path(tmp);data,calls=self.run_guard(p);self.assertEqual(data,(p/'skills.json').read_bytes());self.assertIn('eligible=true',(p/'output').read_text());self.assertIn(hashlib.sha256(data).hexdigest(),(p/'skills-pilot.sha256').read_text())
 def test_existing_pr_and_rename_prevent_snapshot(self):
  for flag in ['blocked','renamed']:
   with self.subTest(flag=flag),tempfile.TemporaryDirectory() as tmp:
    p=Path(tmp)
    with self.assertRaises(SystemExit) as e:self.run_guard(p,**{flag:True})
    self.assertEqual(0,e.exception.code);self.assertFalse((p/'skills.json').exists());self.assertIn('eligible=false',(p/'output').read_text())
 def test_stale_base_fails_closed(self):
  with tempfile.TemporaryDirectory() as tmp:
   p=Path(tmp)
   with self.assertRaises(SystemExit):self.run_guard(p,stale=True)
   self.assertFalse((p/'skills.json').exists())
 def test_invalid_manifest_fails_closed(self):
  with tempfile.TemporaryDirectory() as tmp:
   p=Path(tmp)
   with self.assertRaises(json.JSONDecodeError):self.run_guard(p,invalid=True)
   self.assertFalse((p/'skills.json').exists())

if __name__=='__main__':unittest.main(argv=[sys.argv[0]])
