#!/usr/bin/env python3
"""Print the id of an available iOS Simulator whose name starts with one of the given prefixes
(first prefix that matches wins), newest runtime first. Used by .github/workflows/ios.yml, so the
workflow keeps working when GitHub's Mac image renames or adds devices."""
import json
import subprocess
import sys

devices = json.loads(subprocess.check_output(["xcrun", "simctl", "list", "devices", "available", "-j"]))["devices"]
ios = sorted((runtime for runtime in devices if "iOS" in runtime), reverse=True)
for prefix in sys.argv[1:]:
    for runtime in ios:
        for device in devices[runtime]:
            if device["name"].startswith(prefix):
                print(device["udid"])
                sys.exit(0)
sys.exit("no simulator matches " + ", ".join(sys.argv[1:]))
