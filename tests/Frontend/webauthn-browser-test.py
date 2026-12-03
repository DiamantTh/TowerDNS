# SPDX-License-Identifier: AGPL-3.0-or-later
"""Run in an isolated Linux network namespace with loopback up."""
import http.server
import json
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading
import time

FIXTURE = Path(__file__).with_name("webauthn-browser-fixture.php")


def provide(action, **data):
    return subprocess.run(
        ["php", str(FIXTURE), action],
        input=json.dumps(data),
        capture_output=True,
        text=True,
        check=True,
        timeout=10,
    ).stdout


class Page(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=UTF-8")
        self.end_headers()
        self.wfile.write(b"<!doctype html><title>TowerDNS WebAuthn fixture</title>")


def read_message(stream):
    length = bytearray()
    while (char := stream.read(1)) != b":":
        if not char:
            raise RuntimeError("Firefox disconnected")
        length += char
    return json.loads(stream.read(int(length)))


def connect_marionette(browser):
    for _ in range(100):
        if browser.poll() is not None:
            raise RuntimeError("Firefox exited before Marionette accepted a connection")
        try:
            sock = socket.create_connection(("127.0.0.1", 28574), timeout=1)
            break
        except OSError:
            time.sleep(0.1)
    else:
        raise RuntimeError("Firefox did not open its Marionette port")
    return sock


def main():
    if {name for _, name in socket.if_nameindex()} != {"lo"}:
        raise RuntimeError("Run the fixture in its own network namespace")
    with tempfile.TemporaryDirectory(prefix="towerdns-webauthn-") as directory:
        root = Path(directory)
        subprocess.run(
            ["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
             "-subj", "/CN=TowerDNS fixture CA", "-addext", "basicConstraints=critical,CA:TRUE",
             "-keyout", str(root / "ca.key"), "-out", str(root / "ca.pem")],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=True,
        )
        subprocess.run(
            ["openssl", "req", "-new", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=localhost",
             "-addext", "subjectAltName=DNS:localhost", "-keyout", str(root / "test.key"),
             "-out", str(root / "test.csr")],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=True,
        )
        subprocess.run(
            ["openssl", "x509", "-req", "-days", "1", "-in", str(root / "test.csr"),
             "-CA", str(root / "ca.pem"), "-CAkey", str(root / "ca.key"), "-CAcreateserial",
             "-copy_extensions", "copy", "-out", str(root / "test.pem")],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=True,
        )
        cert_db = "sql:" + directory
        subprocess.run(["certutil", "-N", "--empty-password", "-d", cert_db], check=True)
        subprocess.run(
            ["certutil", "-A", "-d", cert_db, "-n", "TowerDNS fixture CA", "-t", "C,,", "-i", str(root / "ca.pem")],
            check=True,
        )
        (root / "user.js").write_text(
            'user_pref("marionette.port", 28574);\n'
            'user_pref("security.webauth.webauthn_enable_usbtoken", false);\n'
            'user_pref("security.webauth.webauthn_enable_softtoken", true);\n',
            encoding="utf-8",
        )
        with http.server.ThreadingHTTPServer(("127.0.0.1", 443), Page) as server:
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(root / "test.pem", root / "test.key")
            server.socket = context.wrap_socket(server.socket, server_side=True)
            server_thread = threading.Thread(target=server.serve_forever)
            server_thread.start()
            browser = subprocess.Popen(
                ["firefox", "--headless", "--marionette", "--no-remote", "--profile", directory],
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            )
            try:
                with connect_marionette(browser) as sock, sock.makefile("rb") as stream:
                    sock.settimeout(35)
                    read_message(stream)
                    sequence = 0

                    def command(name, params):
                        nonlocal sequence
                        sequence += 1
                        payload = json.dumps([0, sequence, name, params]).encode()
                        sock.sendall(str(len(payload)).encode() + b":" + payload)
                        _, order, error, result = read_message(stream)
                        assert order == sequence, order
                        if error:
                            raise RuntimeError(error)
                        return result

                    command("WebDriver:NewSession", {"capabilities": {"alwaysMatch": {}}})
                    command("WebDriver:Navigate", {"url": "https://localhost/"})
                    command("WebAuthn:AddVirtualAuthenticator", {
                        "protocol": "ctap2", "transport": "usb", "hasResidentKey": True,
                        "hasUserVerification": True, "isUserConsenting": True, "isUserVerified": True,
                    })

                    def ceremony(method, parsed, options):
                        result = command("WebDriver:ExecuteAsyncScript", {"args": [method, parsed, options], "script": """
                            const [method, parsed, options, done] = arguments;
                            (async () => {
                                const publicKey = PublicKeyCredential[parsed](JSON.parse(options));
                                publicKey.timeout = 8000;
                                const credential = await navigator.credentials[method]({publicKey});
                                done({credential: JSON.stringify(credential.toJSON())});
                            })().catch(error => done({error: error.name, message: error.message}));
                        """})["value"]
                        assert "error" not in result, result
                        return result["credential"]

                    options = provide("creation")
                    attestation = ceremony("create", "parseCreationOptionsFromJSON", options)
                    credential = provide("register", credential=attestation, options=options)
                    options = provide("request", credential=credential)
                    assertion = ceremony("get", "parseRequestOptionsFromJSON", options)
                    provide("verify", credential=credential, options=options, assertion=assertion)
                    print("Firefox virtual authenticator registration and signed assertion passed TowerDNS validation")
            finally:
                browser.terminate()
                try:
                    browser.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    browser.kill()
                    browser.wait()
                server.shutdown()
                server_thread.join()


if __name__ == "__main__":
    main()
