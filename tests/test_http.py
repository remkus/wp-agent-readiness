"""Black-box checks against a disposable, loopback-only WordPress fixture."""

import hashlib
import http.client
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import unittest

HOST = "archive.example.test"
ROOT = Path(__file__).resolve().parent
SERVER = "127.0.0.1"
PREFIX = "/wp-agent-readiness"
SEARCH = "/.well-known/search"
SKILL = "/.well-known/agent-skills/search-public-content/SKILL.md"
CATALOG = "/.well-known/api-catalog"
AGENT = "/agents/search"


class Responses(unittest.TestCase):
    """Use a real WordPress bootstrap, HTTP headers and body on each request."""

    @classmethod
    def setUpClass(cls):
        wp = Path(os.environ["WP_TEST_PATH"]).resolve(strict=True)
        if not (wp / ".wp-agent-readiness-test").is_file():
            raise ValueError("Missing test fixture marker")
        tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(tmp.cleanup)
        with socket.socket() as sock:
            sock.bind((SERVER, 0))
            cls.port = sock.getsockname()[1]
        process = subprocess.Popen(
            ["php", "-S", f"{SERVER}:{cls.port}", str(ROOT / "server.php")],
            cwd=tmp.name, env=dict(os.environ, WP_TEST_PATH=str(wp)),
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        cls.addClassCleanup(process.wait, 6)
        cls.addClassCleanup(process.terminate)
        for _ in range(100):
            if process.poll() is not None:
                raise RuntimeError("The PHP HTTP fixture failed to start")
            try:
                with socket.create_connection((SERVER, cls.port), timeout=1):
                    return
            except OSError:
                time.sleep(0.05)
        raise TimeoutError("The PHP HTTP fixture did not start in time")

    def hit(self, path, status=200, method="GET", body=None, fixture="", **headers):
        """Return response headers and decoded bytes without following redirects."""
        connection = http.client.HTTPConnection(SERVER, self.port, timeout=15)
        try:
            request_headers = {"Host": HOST, "X-Fixture": fixture, **headers}
            connection.request(method, path, body=body, headers=request_headers)
            response = connection.getresponse()
            data = response.read().decode("utf-8")
            if status is not None:
                self.assertEqual(status, response.status, (path, data[:150]))
            return response.headers, data
        finally:
            connection.close()

    def test_homepage(self):
        for accept in ("*/*", "text/html", "text/markdown;q=0", "text/html,text/markdown;q=0.1"):
            headers, data = self.hit("/", Accept=accept)
            self.assertEqual(headers.get_content_type(), "text/html")
            self.assertIn("Accept", headers.get_all("Vary", []))
            self.assertIn(CATALOG, " ".join(headers.get_all("Link", [])))
            self.assertIn('name="agent:endpoint"', data)
            self.assertIn("/wp-agent-readiness/assets/search.js", data)
            if os.environ.get("TEST_MODE") == "mu":
                self.assertIn("/mu-plugins/wp-agent-readiness/assets/search.js", data)
        for path in ("/", "/?fresh=1", "/index.md"):
            headers, data = self.hit(path, Accept="text/markdown")
            self.assertEqual("text/markdown", headers.get_content_type())
            self.assertIn("no-store", headers["Cache-Control"])
            self.assertTrue(data.startswith("---\nagent:\n"))
            self.assertIn("Hello world", data)
        _, data = self.hit("/?s=Hello", Accept="text/markdown")
        self.assertNotIn("agent:endpoint", data)

    def test_public_documents(self):
        for path, mime in {
            CATALOG: "application/linkset+json",
            "/.well-known/ai-catalog.json": "application/ai-catalog+json",
            "/.well-known/ard.json": "application/json",
            "/.well-known/agent-search-openapi.json": "application/vnd.oai.openapi+json",
            "/.well-known/agent-card.json": "application/json",
        }.items():
            headers, data = self.hit(path)
            self.assertTrue(json.loads(data))
            self.assertEqual(headers.get_content_type(), mime)
            self.assertEqual("nosniff", headers["X-Content-Type-Options"])
            self.assertEqual("*", headers["Access-Control-Allow-Origin"])
            self.assertIn("max-age=300", headers["Cache-Control"])
            self.assertIn("https://" + HOST, data)
            self.assertNotIn("/wp-admin", data)
            head, body = self.hit(path, method="HEAD")
            self.assertEqual("", body)
            self.assertEqual(headers["Content-Type"], head["Content-Type"])
            self.hit(path, 405, "POST")
        headers, _ = self.hit(CATALOG, Authorization="Bearer fixture")
        self.assertIn("no-store", headers["Cache-Control"])
        _, index = self.hit("/.well-known/agent-skills/index.json")
        _, guide = self.hit(SKILL)
        skill = json.loads(index)["skills"][0]
        self.assertEqual(skill["url"], "https://" + HOST + SKILL)
        self.assertEqual(skill["digest"], "sha256:" + hashlib.sha256(guide.encode()).hexdigest())

    def test_search(self):
        headers, data = self.hit(SEARCH + "?q=Hello")
        self.assertIn("no-store", headers["Cache-Control"])
        self.assertIsNone(headers["Access-Control-Allow-Origin"])
        self.assertIn("Hello world", data)
        for query in ("", "?q=", "?q[]=Hello", "?q=%0D", "?q=" + "a" * 161):
            self.hit(SEARCH + query, 400)
        headers, _ = self.hit(SEARCH, 405, "POST")
        self.assertEqual(headers["Allow"], "GET, HEAD")
        _, head = self.hit(SEARCH + "?q=Hello", method="HEAD")
        self.assertEqual("", head)

    def test_json_rpc(self):
        headers = {"A2A-Version": "1.0", "Content-Type": "application/json; charset=utf-8"}
        request = {"jsonrpc": "2.0", "id": "test", "method": "SendMessage", "params": {
            "message": {"messageId": "query", "role": "ROLE_USER", "parts": [{"text": "Hello"}]},
        }}
        metadata, body = self.hit(AGENT, 200, "POST", json.dumps(request), **headers)
        self.assertIn("no-store", metadata["Cache-Control"])
        message = json.loads(body)["result"]["message"]
        self.assertIn("Hello world", message["parts"][0]["text"])
        self.hit(AGENT, 405)
        self.hit(AGENT, 415, "POST", "{}")
        self.hit(AGENT, 413, "POST", "x" * 8193, **headers)
        _, broken = self.hit(AGENT, 200, "POST", "{", **headers)
        self.assertEqual(-32700, json.loads(broken)["error"]["code"])
        del request["id"]
        _, empty = self.hit(AGENT, 204, "POST", json.dumps(request), **headers)
        self.assertEqual("", empty)

    def test_features_and_boundaries(self):
        for path in ("/auth.md", "/.well-known/poppy.json", PREFIX + CATALOG):
            headers, _ = self.hit(path, None)
            self.assertTrue(headers["X-Test-Theme"], path)
            headers, _ = self.hit(path, fixture="optional")
            self.assertIsNone(headers["X-Test-Theme"], path)
        _, hits = self.hit(PREFIX + SEARCH + "?q=Hello", fixture="optional")
        self.assertIn("Hello world", hits)
        for path in ("/index.md", SKILL, AGENT, "/.well-known/agent-card.json"):
            headers, _ = self.hit(path, None, fixture="off")
            self.assertTrue(headers["X-Test-Theme"], path)
        for mode in ("hidden", "off"):
            _, data = self.hit("/", fixture=mode, Accept="text/markdown")
            self.assertNotIn("search.js", data)
        for path in (CATALOG, SEARCH + "?q=Hello", "/index.md", AGENT):
            headers, _ = self.hit(path, None, fixture="hidden")
            self.assertTrue(headers["X-Test-Theme"], path)
        for path in ("/.well-known/acme-challenge/demo", "/.well-known/oauth-authorization-server"):
            headers, _ = self.hit(path, None)
            self.assertTrue(headers["X-Test-Theme"], path)

    def test_robots(self):
        _, data = self.hit("/robots.txt")
        self.assertNotIn("Content-Signal:", data)
        _, data = self.hit("/robots.txt", fixture="optional")
        self.assertEqual(1, data.count("Content-Signal:"))


if __name__ == "__main__":
    unittest.main(verbosity=2)
