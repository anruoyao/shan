#!/usr/bin/env python3
"""Loopback HTTPS Playwright regression for the book-club auth boundary.

This test deliberately uses the site's normal community login link, the
existing login modal iframe, the existing password form, and the normal
logout URL.  It never creates cookies, edits storage state, reads a CAPTCHA,
or sends a legacy session-sync request.

Required environment variables (the ``CLUB_TEST_*`` spellings are accepted as
the repository convention):

    CLUB_WEB_BASE_URL=https://127.0.0.1:8443
    CLUB_TEST_TOPIC=123
    CLUB_TEST_USERNAME_A=synthetic_a
    CLUB_TEST_PASSWORD_A=...
    CLUB_TEST_USERNAME_B=synthetic_b
    CLUB_TEST_PASSWORD_B=...

The base URL must be HTTPS and one of ``localhost``, ``127.0.0.1`` or ``::1``.
The two accounts must be different.  CAPTCHA is human-entered by default.  A
headless run writes a per-challenge PNG and JSON request into the temporary
output directory and waits for the answer file named by that JSON.  The
CAPTCHA-disabled mode is intentionally guarded by both
``--captcha-mode disabled`` and ``CLUB_WEB_ISOLATED=1``; it is only for an
administrator-confirmed isolated fixture whose CAPTCHA setting is temporarily
disabled.

Example::

    CLUB_WEB_BASE_URL=https://127.0.0.1:8443 \
    CLUB_TEST_TOPIC=123 \
    CLUB_TEST_USERNAME_A=lab_a CLUB_TEST_PASSWORD_A='...' \
    CLUB_TEST_USERNAME_B=lab_b CLUB_TEST_PASSWORD_B='...' \
    python3 tests/club-auth-web.py

No server, database, production endpoint, or application dependency is
started by this file.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import secrets
import sys
import time
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Iterable
from urllib.parse import parse_qs, urljoin, urlsplit, urlunsplit


LOOPBACK_HOSTS = {"localhost", "127.0.0.1", "::1"}
LOGIN_ROUTE_RE = re.compile(r"(?:^|[/?=&])member/login(?:[/.?&#]|$)", re.IGNORECASE)
TOPIC_ID_RE = re.compile(r"^[1-9][0-9]{0,18}$")
REQUEST_KEY_RE = re.compile(r"^[0-9a-f]{32}$")
CSRF_RE = re.compile(r"^[0-9a-f]{64}$")

MOBILE_UA = (
    "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) "
    "AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 "
    "Mobile/15E148 Safari/604.1"
)


class CheckFailure(RuntimeError):
    """An expected browser or HTTP contract did not hold."""


@dataclass(frozen=True)
class Credentials:
    label: str
    username: str
    password: str
    expected_name: str = ""


@dataclass(frozen=True)
class Surface:
    name: str
    viewport: dict[str, int]
    user_agent: str | None


@dataclass
class NetworkGuard:
    """Keep every browser request on the exact configured loopback origin."""

    origin: str
    reply_path: str
    blocked_external: list[dict[str, str]] = field(default_factory=list)
    blocked_posts: list[dict[str, str]] = field(default_factory=list)
    requests: list[dict[str, str]] = field(default_factory=list)

    def _record(self, request: Any) -> dict[str, str]:
        parsed = urlsplit(request.url)
        return {
            "method": str(request.method),
            "path": parsed.path or "/",
            "query": parsed.query,
            "resource_type": str(getattr(request, "resource_type", "")),
        }

    def _is_login_post(self, request: Any) -> bool:
        parsed = urlsplit(request.url)
        if parsed.path not in {"/", "/index.php"}:
            return False
        return LOGIN_ROUTE_RE.search(parsed.query) is not None

    def route(self, route: Any) -> None:
        request = route.request
        parsed = urlsplit(request.url)
        scheme = parsed.scheme.lower()
        if scheme in {"about", "data", "blob"}:
            route.continue_()
            return
        if scheme not in {"http", "https"}:
            self.blocked_external.append({"url": f"{scheme}:", "reason": "scheme"})
            route.abort("blockedbyclient")
            return
        request_origin = origin_of(request.url)
        if request_origin != self.origin:
            self.blocked_external.append(
                {"origin": request_origin, "path": parsed.path or "/", "reason": "origin"}
            )
            route.abort("blockedbyclient")
            return

        record = self._record(request)
        self.requests.append(record)
        if str(request.method).upper() == "POST":
            allowed = self._is_login_post(request) or (parsed.path or "/") == self.reply_path
            if not allowed:
                self.blocked_posts.append(record)
                route.abort("blockedbyclient")
                return
        route.continue_()

    def summary(self) -> dict[str, Any]:
        return {
            "blocked_external": self.blocked_external,
            "blocked_posts": self.blocked_posts,
            "requests": self.requests,
        }


class CaptchaBroker:
    """Expose CAPTCHA pixels to a human without OCR or session manipulation."""

    def __init__(self, output_dir: Path, timeout_seconds: int) -> None:
        self.output_dir = output_dir
        self.timeout_seconds = timeout_seconds

    def _answer_from_files(self, answer_path: Path, request_path: Path) -> str:
        deadline = time.monotonic() + self.timeout_seconds
        while time.monotonic() < deadline:
            if answer_path.is_file():
                value = answer_path.read_text(encoding="utf-8").strip()
                if value:
                    return value[:32]
            if request_path.is_file():
                try:
                    payload = json.loads(request_path.read_text(encoding="utf-8"))
                except (OSError, ValueError):
                    payload = {}
                value = payload.get("answer") if isinstance(payload, dict) else None
                if isinstance(value, str) and value.strip():
                    return value.strip()[:32]
            time.sleep(0.25)
        return ""

    def ask(self, frame: Any, surface: str, account: str) -> str:
        image = frame.locator("#codeimg")
        image.wait_for(state="visible", timeout=10_000)
        stamp = f"{int(time.time())}-{secrets.token_hex(4)}"
        prefix = self.output_dir / f"captcha-{surface}-{account}-{stamp}"
        image_path = prefix.with_suffix(".png")
        request_path = prefix.with_suffix(".json")
        answer_path = prefix.with_suffix(".answer")
        image.screenshot(path=str(image_path))
        request_path.write_text(
            json.dumps(
                {
                    "kind": "club-auth-captcha",
                    "surface": surface,
                    "account": account,
                    "image_path": str(image_path),
                    "answer_path": str(answer_path),
                    "answer": "",
                    "expires_at": datetime.fromtimestamp(
                        time.time() + self.timeout_seconds, timezone.utc
                    ).isoformat(),
                },
                ensure_ascii=False,
                indent=2,
            )
            + "\n",
            encoding="utf-8",
        )
        print(
            f"[captcha] {surface}/{account}: inspect {image_path}; "
            f"write only the code to {answer_path} (or add answer to {request_path})",
            flush=True,
        )
        if sys.stdin.isatty():
            try:
                typed = input("[captcha] code: ").strip()
            except EOFError:
                typed = ""
            if typed:
                return typed[:32]
        value = self._answer_from_files(answer_path, request_path)
        if not value:
            raise CheckFailure(
                f"CAPTCHA answer timed out for {surface}/{account}; "
                f"see {image_path} and {request_path}"
            )
        return value


def now_iso() -> str:
    return datetime.now(timezone.utc).isoformat()


def env_first(*names: str) -> str:
    for name in names:
        value = os.environ.get(name, "").strip()
        if value:
            return value
    return ""


def positive_id(value: str, label: str) -> int:
    if not TOPIC_ID_RE.fullmatch(value.strip()):
        raise CheckFailure(f"{label} must be a positive decimal ID")
    result = int(value)
    if str(result) != value.strip():
        raise CheckFailure(f"{label} is outside the supported integer range")
    return result


def normalise_base(value: str) -> str:
    raw = value.strip()
    if not raw:
        raise CheckFailure("CLUB_WEB_BASE_URL is required")
    try:
        parsed = urlsplit(raw)
        hostname = (parsed.hostname or "").lower().rstrip(".")
        port = parsed.port
    except ValueError as error:
        raise CheckFailure(f"invalid CLUB_WEB_BASE_URL: {error}") from error
    if parsed.scheme.lower() != "https":
        raise CheckFailure("CLUB_WEB_BASE_URL must use HTTPS")
    if hostname not in LOOPBACK_HOSTS:
        raise CheckFailure("CLUB_WEB_BASE_URL must use localhost, 127.0.0.1, or ::1")
    if parsed.username or parsed.password:
        raise CheckFailure("CLUB_WEB_BASE_URL must not contain credentials")
    if parsed.query or parsed.fragment:
        raise CheckFailure("CLUB_WEB_BASE_URL must not contain a query or fragment")
    if parsed.path not in {"", "/"}:
        raise CheckFailure("CLUB_WEB_BASE_URL must identify the loopback origin, not a path")
    if port is not None and not (1 <= port <= 65535):
        raise CheckFailure("CLUB_WEB_BASE_URL has an invalid port")
    # Preserve an explicit IPv6 bracket and an explicit non-default port, but
    # canonicalise the trailing slash so path joining cannot escape the origin.
    netloc = parsed.netloc
    return urlunsplit(("https", netloc, "", "", ""))


def origin_of(url: str) -> str:
    parsed = urlsplit(url)
    hostname = (parsed.hostname or "").lower().rstrip(".")
    host = f"[{hostname}]" if ":" in hostname else hostname
    port = parsed.port
    if port is None or (parsed.scheme.lower() == "https" and port == 443):
        return f"{parsed.scheme.lower()}://{host}"
    return f"{parsed.scheme.lower()}://{host}:{port}"


def local_url(base: str, path: str) -> str:
    if not path.startswith("/"):
        path = "/" + path
    return urljoin(base + "/", path.lstrip("/"))


def safe_url(url: str) -> str:
    """Keep loopback paths useful while redacting credential-like parameters."""
    parsed = urlsplit(url)
    query: list[tuple[str, str]] = []
    for key, values in parse_qs(parsed.query, keep_blank_values=True).items():
        for value in values:
            query.append((key, "[redacted]" if key.lower() in {"password", "passwd", "pwd", "secret", "token"} else value))
    encoded = "&".join(f"{key}={value}" for key, value in query)
    return urlunsplit((parsed.scheme, parsed.netloc, parsed.path, encoded, parsed.fragment))


def wait_quiet(page: Any, timeout_ms: int = 3_000) -> None:
    try:
        page.wait_for_load_state("networkidle", timeout=timeout_ms)
    except Exception:
        # Some fixture pages keep a long-lived resource open.  DOM readiness is
        # enough for this form-based regression and avoids hiding the real check.
        pass


def assert_same_origin(url: str, expected_origin: str, label: str) -> str:
    parsed = urlsplit(url)
    if parsed.scheme not in {"http", "https"}:
        raise CheckFailure(f"{label} is not an HTTP(S) URL")
    actual = origin_of(url)
    if actual != expected_origin:
        raise CheckFailure(f"{label} escaped the configured loopback origin: {safe_url(url)}")
    return url


def response_status(response: Any) -> int:
    status = int(response.status)
    if status <= 0:
        raise CheckFailure("browser received no HTTP response")
    return status


def find_login_link(page: Any, expected_origin: str) -> Any:
    links = page.locator("a[href]")
    for index in range(links.count()):
        link = links.nth(index)
        href = link.get_attribute("href") or ""
        if not href:
            continue
        absolute = urljoin(page.url, href)
        if LOGIN_ROUTE_RE.search(urlsplit(absolute).path + "?" + urlsplit(absolute).query):
            assert_same_origin(absolute, expected_origin, "community login link")
            if link.is_visible():
                return link
    raise CheckFailure("community topic did not expose its original login link")


def wait_auth_frame(page: Any) -> Any:
    page.locator("#shAuthModal").wait_for(state="visible", timeout=15_000)
    page.wait_for_function(
        "() => { const node = document.querySelector('#shAuthModal'); return node && !node.hidden; }",
        timeout=15_000,
    )
    frame = page.locator("#shAuthModalFrame")
    frame.wait_for(state="visible", timeout=15_000)
    frame_locator = page.frame_locator("#shAuthModalFrame")
    frame_locator.locator("#shLoginForm").wait_for(state="visible", timeout=15_000)
    return frame_locator


def discover_display_name(page: Any, topic_url: str, home_path: str) -> str:
    page.goto(urljoin(page.url, home_path), wait_until="domcontentloaded", timeout=20_000)
    wait_quiet(page)
    display_name = ""
    selectors = (
        "#loginInfo .pc-userdrop__name",
        "#LoginBox a[href*='member/index']",
        "#LoginBox a.icon-person[href*='member/index']",
    )
    for selector in selectors:
        locator = page.locator(selector)
        if locator.count() and locator.first.is_visible():
            value = locator.first.inner_text().strip()
            if value:
                display_name = value
                break
    if not display_name:
        raise CheckFailure("normal login completed but the site did not render the member identity")
    page.goto(topic_url, wait_until="domcontentloaded", timeout=20_000)
    wait_quiet(page)
    return display_name


def login_from_community(
    page: Any,
    topic_url: str,
    surface: Surface,
    account: Credentials,
    expected_origin: str,
    captcha_mode: str,
    captcha: CaptchaBroker,
) -> str:
    response = page.goto(topic_url, wait_until="domcontentloaded", timeout=20_000)
    if response is None or response_status(response) != 200:
        raise CheckFailure(f"{surface.name}: topic did not load with HTTP 200")
    wait_quiet(page)
    if page.locator("form.club-form").count():
        raise CheckFailure(f"{surface.name}: fresh context unexpectedly has a writable form")
    link = find_login_link(page, expected_origin)
    link.click(timeout=10_000)
    frame = wait_auth_frame(page)
    frame_url = page.locator("#shAuthModalFrame").get_attribute("src") or ""
    assert_same_origin(frame_url, expected_origin, "login iframe")
    frame_query = parse_qs(urlsplit(frame_url).query)
    if frame_query.get("auth_modal") != ["1"]:
        raise CheckFailure("login iframe did not use the original auth_modal form")
    if frame_query.get("auth_parent_origin") != [expected_origin]:
        raise CheckFailure("login iframe lacks the same-origin parent binding")

    username = frame.locator("#username")
    password = frame.locator("#password")
    checkcode = frame.locator("#checkcode")
    if username.count() != 1 or password.count() != 1:
        raise CheckFailure("original login form is missing username or password controls")
    if captcha_mode == "human" and not checkcode.count():
        raise CheckFailure(
            "human CAPTCHA mode expected the original CAPTCHA field; "
            "use --captcha-mode disabled only with CLUB_WEB_ISOLATED=1"
        )
    if captcha_mode == "disabled" and checkcode.count():
        raise CheckFailure("CAPTCHA-disabled mode was requested but the original form still has CAPTCHA")
    username.fill(account.username)
    password.fill(account.password)
    if checkcode.count():
        value = captcha.ask(frame, surface.name, account.label)
        if not value:
            raise CheckFailure("empty CAPTCHA answer")
        checkcode.fill(value)
    submit = frame.locator("#shLoginForm [type='submit']")
    if submit.count() != 1:
        raise CheckFailure("original login form is missing its submit control")
    submit.click(timeout=10_000)
    page.wait_for_function(
        "() => { const node = document.querySelector('#shAuthModal'); return !node || node.hidden; }",
        timeout=20_000,
    )
    page.wait_for_url(re.compile(r"/club/t/[1-9][0-9]{0,18}/"), timeout=20_000)
    wait_quiet(page)
    if urlsplit(page.url).path != urlsplit(topic_url).path:
        raise CheckFailure(f"login did not return to the requested community topic: {safe_url(page.url)}")
    form = page.locator("form.club-form")
    if form.count() != 1:
        raise CheckFailure("authenticated community topic did not render exactly one reply form")
    home_path = "/wap/" if surface.user_agent else "/"
    return discover_display_name(page, topic_url, home_path)


def logout(page: Any, base: str, topic_url: str, expected_origin: str) -> None:
    logout_url = local_url(base, "/?member/logout/")
    assert_same_origin(logout_url, expected_origin, "logout URL")
    response = page.goto(logout_url, wait_until="domcontentloaded", timeout=20_000)
    if response is not None and response_status(response) >= 500:
        raise CheckFailure(f"normal logout returned HTTP {response.status}")
    wait_quiet(page)
    page.goto(topic_url, wait_until="domcontentloaded", timeout=20_000)
    wait_quiet(page)
    if page.locator("form.club-form").count():
        raise CheckFailure("normal logout left a writable community form in the control page")


def assert_guest_401(page: Any, topic_id: int, expected_origin: str) -> int:
    endpoint = local_url(expected_origin, f"/club/t/{topic_id}/replies/")
    assert_same_origin(endpoint, expected_origin, "guest reply endpoint")
    result = page.evaluate(
        """
        async ({endpoint, key}) => {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({body: '游客回帖应被拒绝', request_key: key, csrf: ''}),
            });
            return {status: response.status};
        }
        """,
        {"endpoint": endpoint, "key": secrets.token_hex(16)},
    )
    status = int(result.get("status", 0))
    if status != 401:
        raise CheckFailure(f"guest reply expected HTTP 401, got {status}")
    return status


def submit_existing_form(page: Any, expected_status: int, label: str, body: str | None = None) -> int:
    form = page.locator("form.club-form")
    if form.count() != 1:
        raise CheckFailure(f"{label}: stale or fresh reply form is not present")
    action = form.get_attribute("action") or ""
    if not action:
        raise CheckFailure(f"{label}: reply form has no action")
    csrf = form.locator("input[name='csrf']").input_value()
    request_key = form.locator("input[name='request_key']").input_value()
    if not CSRF_RE.fullmatch(csrf):
        raise CheckFailure(f"{label}: captured form has no canonical CSRF token")
    if not REQUEST_KEY_RE.fullmatch(request_key):
        raise CheckFailure(f"{label}: captured form has no canonical request key")
    textarea = form.locator("textarea[name='body']")
    if textarea.count() != 1:
        raise CheckFailure(f"{label}: reply textarea is missing")
    # The production form marks body as required.  Stale-form checks must
    # still issue the real POST, so fill a harmless synthetic body when the
    # caller is testing only the session/CSRF boundary.
    textarea.fill(body if body is not None else f"{label} stale-form probe")
    expected_action = urljoin(page.url, action)
    expected_path = urlsplit(expected_action).path

    def is_reply_response(response: Any) -> bool:
        request = response.request
        parsed = urlsplit(request.url)
        return str(request.method).upper() == "POST" and parsed.path == expected_path

    with page.expect_response(is_reply_response, timeout=20_000) as response_info:
        form.locator("button[type='submit']").click(timeout=10_000, no_wait_after=True)
    response = response_info.value
    status = response_status(response)
    try:
        page.wait_for_load_state("domcontentloaded", timeout=15_000)
    except Exception:
        pass
    if status != expected_status:
        raise CheckFailure(f"{label}: expected HTTP {expected_status}, got {status}")
    return status


def verify_reply(page: Any, body: str, expected_name: str) -> None:
    page.wait_for_selector("article.club-reply", timeout=15_000)
    matches = page.locator("article.club-reply").filter(has_text=body)
    if matches.count() != 1:
        raise CheckFailure("successful reply was not rendered exactly once")
    byline = matches.first.locator(".club-byline")
    displayed = byline.inner_text().strip()
    if not displayed:
        raise CheckFailure("successful reply did not render an author byline")
    if expected_name not in displayed:
        raise CheckFailure(
            f"reply author mismatch: expected the logged-in display name in byline, got {displayed!r}"
        )


def make_context(browser: Any, surface: Surface, guard: NetworkGuard) -> Any:
    kwargs: dict[str, Any] = {
        "service_workers": "block",
        "viewport": surface.viewport,
        "locale": "zh-CN",
        "timezone_id": "Asia/Shanghai",
        "reduced_motion": "reduce",
        "ignore_https_errors": True,
    }
    if surface.user_agent:
        kwargs["user_agent"] = surface.user_agent
    context = browser.new_context(**kwargs)
    context.route("**/*", guard.route)
    route_websocket = getattr(context, "route_web_socket", None)
    if route_websocket is not None:
        route_websocket("**/*", lambda websocket: websocket.close())
    return context


def exercise_surface(
    browser: Any,
    base: str,
    topic_id: int,
    surface: Surface,
    first: Credentials,
    second: Credentials,
    captcha_mode: str,
    captcha: CaptchaBroker,
    timeout_seconds: int,
) -> dict[str, Any]:
    expected_origin = origin_of(base)
    topic_url = local_url(base, f"/club/t/{topic_id}/")
    reply_path = f"/club/t/{topic_id}/replies/"
    guard = NetworkGuard(expected_origin, reply_path)
    context = make_context(browser, surface, guard)
    guest_context: Any | None = None
    result: dict[str, Any] = {"surface": surface.name, "account_sequence": [first.label, second.label, first.label]}
    try:
        # The first browser context is a real guest and performs the explicit
        # 401 check without importing a session from another context.
        guest_guard = NetworkGuard(expected_origin, reply_path)
        guest_context = make_context(browser, surface, guest_guard)
        guest_page = guest_context.new_page()
        guest_response = guest_page.goto(topic_url, wait_until="domcontentloaded", timeout=20_000)
        if guest_response is None or response_status(guest_response) != 200:
            raise CheckFailure(f"{surface.name}: guest topic did not load with HTTP 200")
        wait_quiet(guest_page)
        if guest_page.locator("form.club-form").count():
            raise CheckFailure(f"{surface.name}: guest topic exposed a reply form")
        result["guest_reply_status"] = assert_guest_401(guest_page, topic_id, expected_origin)
        if guest_guard.blocked_external or guest_guard.blocked_posts:
            raise CheckFailure(f"{surface.name}: guest browser emitted blocked requests")
        guest_context.close()
        guest_context = None

        control = context.new_page()
        display_first = login_from_community(
            control, topic_url, surface, first, expected_origin, captcha_mode, captcha
        )
        result["first_display_name"] = display_first
        # Optional explicit expected names are checked in addition to the name
        # read back from the logged-in page; the reply must use the same value.
        if first.expected_name and first.expected_name not in display_first:
            raise CheckFailure(f"{surface.name}: first account identity mismatch")

        # Preserve three independent copies of the original A form.  Each tab
        # keeps the DOM token while the shared browser context is logged out or
        # switched by the control page.
        stale_logout = context.new_page()
        stale_switch = context.new_page()
        stale_same = context.new_page()
        for stale_page in (stale_logout, stale_switch, stale_same):
            stale_page.goto(topic_url, wait_until="domcontentloaded", timeout=20_000)
            wait_quiet(stale_page)
            if stale_page.locator("form.club-form").count() != 1:
                raise CheckFailure(f"{surface.name}: could not preserve an authenticated old form")

        logout(control, base, topic_url, expected_origin)
        result["logout_old_form_status"] = submit_existing_form(
            stale_logout, 401, f"{surface.name}: old form after logout"
        )

        display_second = login_from_community(
            control, topic_url, surface, second, expected_origin, captcha_mode, captcha
        )
        result["second_display_name"] = display_second
        if second.expected_name and second.expected_name not in display_second:
            raise CheckFailure(f"{surface.name}: second account identity mismatch")
        if display_first == display_second:
            raise CheckFailure(f"{surface.name}: two synthetic accounts rendered the same display name")
        result["switch_old_form_status"] = submit_existing_form(
            stale_switch, 403, f"{surface.name}: old form after account switch"
        )

        logout(control, base, topic_url, expected_origin)
        display_relogin = login_from_community(
            control, topic_url, surface, first, expected_origin, captcha_mode, captcha
        )
        if display_relogin != display_first:
            raise CheckFailure(f"{surface.name}: same account did not restore the same display identity")
        result["same_relogin_old_form_status"] = submit_existing_form(
            stale_same, 403, f"{surface.name}: old form after same-account re-login"
        )

        # Avoid turning the normal ten-second per-member limiter into a flaky
        # failure when this regression is intentionally re-run on the same
        # fixture topic immediately after a previous run.
        if timeout_seconds > 0:
            time.sleep(timeout_seconds)
        control.reload(wait_until="domcontentloaded", timeout=20_000)
        wait_quiet(control)
        fresh = control.locator("form.club-form")
        if fresh.count() != 1:
            raise CheckFailure(f"{surface.name}: refreshed legal form was not writable")
        body = f"club-auth-web {surface.name} {time.time_ns()}"
        result["reply_body"] = body
        result["final_reply_status"] = submit_existing_form(
            control, 303, f"{surface.name}: refreshed legal form", body=body
        )
        verify_reply(control, body, display_relogin)
        result["reply_author_display_name"] = display_relogin
        result["status"] = "pass"
    finally:
        result["network"] = guard.summary()
        if guest_context is not None:
            guest_context.close()
        context.close()
    if guard.blocked_external or guard.blocked_posts:
        raise CheckFailure(f"{surface.name}: browser emitted blocked non-loopback or unexpected POST traffic")
    return result


def load_credentials(label: str) -> Credentials:
    suffix = label.upper()
    username = env_first(f"CLUB_WEB_USERNAME_{suffix}", f"CLUB_TEST_USERNAME_{suffix}")
    password = env_first(f"CLUB_WEB_PASSWORD_{suffix}", f"CLUB_TEST_PASSWORD_{suffix}")
    expected_name = env_first(f"CLUB_WEB_NICKNAME_{suffix}", f"CLUB_TEST_NICKNAME_{suffix}")
    if not username or not password:
        raise CheckFailure(
            f"set CLUB_WEB_USERNAME_{suffix}/CLUB_WEB_PASSWORD_{suffix} "
            f"(or CLUB_TEST_USERNAME_{suffix}/CLUB_TEST_PASSWORD_{suffix})"
        )
    return Credentials(label.lower(), username, password, expected_name)


def parse_args(argv: Iterable[str] | None = None) -> argparse.Namespace:
    env_mode = os.environ.get("CLUB_WEB_CAPTCHA_MODE", "human").strip().lower() or "human"
    parser = argparse.ArgumentParser(
        description="Run the real PC/mobile-UA book-club auth regression against one loopback HTTPS site.",
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog=(
            "The test only accepts HTTPS loopback origins and never starts a server or database.\n"
            "Default CAPTCHA mode is human: inspect the emitted PNG and type the original code.\n"
            "Disabled mode additionally requires CLUB_WEB_ISOLATED=1."
        ),
    )
    parser.add_argument("--base-url", default=env_first("CLUB_WEB_BASE_URL", "CLUB_TEST_BASE_URL"), help="HTTPS loopback origin (or CLUB_WEB_BASE_URL)")
    parser.add_argument("--topic-id", default=env_first("CLUB_TEST_TOPIC", "CLUB_WEB_TOPIC_ID"), help="initial public topic ID (or CLUB_TEST_TOPIC)")
    parser.add_argument("--captcha-mode", choices=("human", "disabled"), default=env_mode, help="CAPTCHA handling mode (default: %(default)s)")
    parser.add_argument("--captcha-timeout", type=int, default=int(os.environ.get("CLUB_WEB_CAPTCHA_TIMEOUT", "300")), help="seconds to wait for a human CAPTCHA answer")
    parser.add_argument("--output-dir", default=os.environ.get("CLUB_WEB_OUTPUT_DIR", f"/tmp/club-auth-web-{os.getpid()}"), help="temporary evidence directory")
    parser.add_argument("--cooldown-seconds", type=int, default=int(os.environ.get("CLUB_WEB_REPLY_COOLDOWN", "11")), help="wait before the final legal reply (default: 11)")
    return parser.parse_args(argv)


def main(argv: Iterable[str] | None = None) -> int:
    try:
        args = parse_args(argv)
    except ValueError as error:
        print(f"argument error: {error}", file=sys.stderr)
        return 2
    try:
        base = normalise_base(args.base_url)
        topic_id = positive_id(args.topic_id, "topic ID")
        if args.captcha_mode not in {"human", "disabled"}:
            raise CheckFailure("--captcha-mode must be human or disabled")
        if args.captcha_timeout <= 0:
            raise CheckFailure("--captcha-timeout must be positive")
        if args.cooldown_seconds < 0:
            raise CheckFailure("--cooldown-seconds cannot be negative")
        if args.captcha_mode == "disabled" and os.environ.get("CLUB_WEB_ISOLATED") != "1":
            raise CheckFailure("disabled CAPTCHA mode requires CLUB_WEB_ISOLATED=1")
        first = load_credentials("a")
        second = load_credentials("b")
        if first.username == second.username:
            raise CheckFailure("the two synthetic accounts must have distinct usernames")
        output_dir = Path(args.output_dir).expanduser().resolve()
        output_dir.mkdir(parents=True, exist_ok=True)
    except (CheckFailure, ValueError) as error:
        print(f"argument error: {error}", file=sys.stderr)
        return 2

    report: dict[str, Any] = {
        "started_at": now_iso(),
        "base_url": base,
        "topic_id": topic_id,
        "captcha_mode": args.captcha_mode,
        "surfaces": [],
        "policy": {
            "https_loopback_only": True,
            "session_injection": False,
            "captcha_bypass": False,
            "external_origins": "blocked",
            "unexpected_posts": "blocked",
        },
    }
    try:
        from playwright.sync_api import sync_playwright

        captcha = CaptchaBroker(output_dir, args.captcha_timeout)
        surfaces = (
            Surface("pc", {"width": 1440, "height": 950}, None),
            Surface("mobile", {"width": 390, "height": 844}, MOBILE_UA),
        )
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(headless=True, args=["--disable-background-networking"])
            try:
                for surface in surfaces:
                    print(f"[run] {surface.name}: guest 401, logout 401, switch 403, same-login 403, final 303", flush=True)
                    surface_first, surface_second = (
                        (first, second) if surface.name == "pc" else (second, first)
                    )
                    report["surfaces"].append(
                        exercise_surface(
                            browser,
                            base,
                            topic_id,
                            surface,
                            surface_first,
                            surface_second,
                            args.captcha_mode,
                            captcha,
                            args.cooldown_seconds,
                        )
                    )
            finally:
                browser.close()
    except Exception as error:
        report["status"] = "fail"
        report["error"] = str(error).splitlines()[0]
        report_path = output_dir / "club-auth-web.json"
        report_path.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        print(f"FAIL: {report['error']}", file=sys.stderr)
        print(f"[report] {report_path}", file=sys.stderr)
        return 1

    report["finished_at"] = now_iso()
    report["status"] = "pass"
    report_path = output_dir / "club-auth-web.json"
    report_path.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print("PASS: PC/mobile-UA community auth and stale-form invalidation", flush=True)
    print(f"[report] {report_path}", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
