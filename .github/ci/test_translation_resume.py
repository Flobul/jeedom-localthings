#!/usr/bin/env python3
"""Exercise the actual continuation shell with local gh/sleep stand-ins only."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[2]
TRANSLATION = ROOT / ".github/workflows/translation.yml"
CANDIDATE = "a" * 40


def continuation_shell():
    text = TRANSLATION.read_text(encoding="utf-8")
    marker = "      - name: Await successful CI and resume Release\n"
    if marker not in text:
        raise AssertionError("Missing post-translation Release continuation")
    block = text.split(marker, 1)[1].split("        run: |\n", 1)[1]
    lines = []
    for line in block.splitlines():
        if line and not line.startswith("          "):
            break
        lines.append(line[10:])
    return "\n".join(lines) + "\n"


class TranslationResumeTests(unittest.TestCase):
    def run_shell(self, runs, heads=None, resume="true", dispatch_error=False):
        # Explicit scratch root: never contact GitHub or an active installation.
        scratch = os.environ.get("TMPDIR")
        self.assertTrue(scratch, "TMPDIR must identify an isolated scratch root")
        with tempfile.TemporaryDirectory(prefix="translation-resume-", dir=scratch) as tmp:
            root = Path(tmp)
            (root / "fixture.json").write_text(json.dumps({
                "runs": runs, "heads": heads or [CANDIDATE],
                "dispatch_error": dispatch_error,
            }), encoding="utf-8")
            gh = root / "gh"
            gh.write_text("#!/usr/bin/env python3\n" + textwrap.dedent('''\
                import json, os, pathlib, sys
                root = pathlib.Path(os.environ["MOCK_ROOT"])
                fixture = json.loads((root / "fixture.json").read_text())
                state_file = root / "state.json"
                state = json.loads(state_file.read_text()) if state_file.exists() else {}
                args = sys.argv[1:]
                with (root / "calls.jsonl").open("a") as log:
                    log.write(json.dumps(args) + "\\n")
                if args[:2] == ["run", "list"]:
                    index = state.get("runs", 0)
                    print(json.dumps(fixture["runs"][min(index, len(fixture["runs"]) - 1)]))
                    state["runs"] = index + 1
                elif args[:1] == ["api"]:
                    index = state.get("heads", 0)
                    print(fixture["heads"][min(index, len(fixture["heads"]) - 1)])
                    state["heads"] = index + 1
                elif args[:3] == ["workflow", "run", "release.yml"]:
                    if fixture["dispatch_error"]:
                        sys.exit(1)
                else:
                    sys.exit("Unexpected gh arguments: " + repr(args))
                state_file.write_text(json.dumps(state))
                '''), encoding="utf-8")
            gh.chmod(0o755)
            sleep = root / "sleep"
            sleep.write_text("#!/bin/sh\nexit 0\n", encoding="utf-8")
            sleep.chmod(0o755)
            env = dict(os.environ, PATH=f"{root}:{os.environ['PATH']}",
                       MOCK_ROOT=tmp, GITHUB_REPOSITORY="owner/plugin",
                       DEFAULT_BRANCH="main", CANDIDATE_SHA=CANDIDATE,
                       RESUME_RELEASE=resume, GH_TOKEN="local-test-not-a-secret")
            result = subprocess.run(["bash", "-c", continuation_shell()], env=env,
                                    capture_output=True, text=True, timeout=120)
            log = root / "calls.jsonl"
            calls = [json.loads(line) for line in log.read_text().splitlines()] if log.exists() else []
            return result, calls

    @staticmethod
    def ci_run(status="completed", conclusion="success", sha=CANDIDATE, branch="main"):
        return {"status": status, "conclusion": conclusion, "headSha": sha, "headBranch": branch}

    def test_waits_until_exact_candidate_ci_is_completed(self):
        result, calls = self.run_shell([
            [self.ci_run("in_progress", "success")], [self.ci_run()],
        ])
        self.assertEqual(result.returncode, 0, result.stderr)
        dispatches = [call for call in calls if call[:2] == ["workflow", "run"]]
        self.assertEqual(dispatches, [["workflow", "run", "release.yml", "--repo", "owner/plugin",
                                      "--ref", "main", "-f", "mode=release", "-f",
                                      f"ref={CANDIDATE}", "-f", "translation_mode=enforce"]])
        self.assertEqual(sum(call[:2] == ["run", "list"] for call in calls), 2)


    def assert_no_release(self, calls):
        self.assertFalse(any(call[:2] == ["workflow", "run"] for call in calls))

    def test_completed_unsuccessful_ci_refuses_release(self):
        for conclusion in ("failure", "cancelled", "timed_out", "skipped", "neutral", ""):
            with self.subTest(conclusion=conclusion):
                result, calls = self.run_shell([[self.ci_run(conclusion=conclusion)]])
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("CI did not succeed", result.stderr)
                self.assert_no_release(calls)

    def test_stale_candidate_refuses_release(self):
        for heads in (["b" * 40], [CANDIDATE, "b" * 40]):
            with self.subTest(heads=heads):
                result, calls = self.run_shell([[self.ci_run()]], heads=heads)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("became stale", result.stderr)
                self.assert_no_release(calls)

    def test_missing_or_unfinished_ci_times_out_without_release(self):
        for runs in ([], [self.ci_run("in_progress", "success")],
                     [self.ci_run(sha="b" * 40)], [self.ci_run(branch="other")]):
            with self.subTest(runs=runs):
                result, calls = self.run_shell([runs])
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("Timed out", result.stderr)
                self.assertEqual(sum(call[:2] == ["run", "list"] for call in calls), 60)
                self.assert_no_release(calls)

    def test_newest_matching_ci_must_finish_even_if_older_ci_succeeded(self):
        result, calls = self.run_shell([
            [self.ci_run("queued", ""), self.ci_run()],
            [self.ci_run(conclusion="failure"), self.ci_run()],
        ])
        self.assertNotEqual(result.returncode, 0)
        self.assert_no_release(calls)
        self.assertEqual(sum(call[:2] == ["run", "list"] for call in calls), 2)

    def test_normal_manual_translation_does_not_resume_release(self):
        result, calls = self.run_shell([[self.ci_run()]], resume="false")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(calls, [])
        text = TRANSLATION.read_text(encoding="utf-8")
        self.assertIn("        default: false\n        type: boolean", text)
        self.assertIn("if: inputs.resume_release && needs.translate.outputs.candidate_sha != ''", text)
        self.assertIn("candidate_sha: ${{ steps.merge.outputs.candidate_sha }}", text)
        self.assertIn('echo "candidate_sha=$default_sha" >> "$GITHUB_OUTPUT"', text)

    def test_release_request_carries_only_existing_publication_authorization(self):
        text = (ROOT / ".github/workflows/release.yml").read_text(encoding="utf-8")
        request = text.split("  request-translations:", 1)[1].split("  publish:", 1)[0]
        self.assertIn("RESUME_RELEASE: ${{ needs.plan.outputs.authorized }}", request)
        self.assertIn('-f "resume_release=$RESUME_RELEASE"', request)

    def test_ambiguous_dispatch_failure_is_not_retried(self):
        result, calls = self.run_shell([[self.ci_run()]], dispatch_error=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(sum(call[:2] == ["workflow", "run"] for call in calls), 1)


if __name__ == "__main__":
    unittest.main()
