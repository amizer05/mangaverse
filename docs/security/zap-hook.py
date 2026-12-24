"""ZAP hook for the logged-in scans: zap-full-scan.py ... --hook=/zap/wrk/zap-hook.py

Reads from the environment (never store these values in the repository):
ZAP_COOKIE   session cookie of a test account
ZAP_TOKEN    API token of the same account
ZAP_PATHS    space-separated API paths to add, because the spider only finds links
ZAP_EXCLUDE  space-separated URL patterns to skip, such as logout
"""
import os
import re
from urllib.parse import urlsplit


def zap_started(zap, target):
    cookie, token = os.environ["ZAP_COOKIE"], os.environ["ZAP_TOKEN"]
    # Send the login only to the scanned site. Without this filter it goes to every host that ZAP contacts.
    site = urlsplit(target)
    only_target = f"^{re.escape(f'{site.scheme}://{site.netloc}')}([/?].*)?$"
    for name, value in (("Cookie", cookie), ("Authorization", f"Bearer {token}")):
        zap.replacer.add_rule(name, True, "REQ_HEADER", False, name, value, url=only_target)
    # The DOM XSS rule starts several browsers and crashed ZAP on a laptop with little free memory.
    print("DOM XSS off:", zap.ascan.set_scanner_alert_threshold("40026", "OFF", "Default Policy"))
    for pattern in os.environ["ZAP_EXCLUDE"].split():
        zap.spider.exclude_from_scan(pattern)
        zap.ascan.exclude_from_scan(pattern)
    for path in os.environ["ZAP_PATHS"].split():
        zap.core.access_url(target.rstrip("/") + path)


def zap_pre_shutdown(zap):
    with open("/zap/wrk/urls.txt", "w") as f:
        f.write("\n".join(sorted(zap.core.urls())) + "\n")
