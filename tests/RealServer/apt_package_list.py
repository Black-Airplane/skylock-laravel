"""
apt's own account of what's installed and what each of its sources offers,
for RealServerTest to hold the reporter's package list against. Run with
the system Python, which has python3-apt:

    /usr/bin/python3 apt_package_list.py [--status FILE]

--status reads that package list instead of dpkg's.

Prints one line of JSON: every installed package with its architecture,
version and whether it's held, and every version apt knows of it, newest
first: how it compares with the installed one (apt's own ordering), and
the list files it's in with the source package each says it's built from.
"""

import functools
import json
import os
import sys

import apt.progress.base
import apt_pkg

arguments = dict(zip(sys.argv[1::2], sys.argv[2::2]))

apt_pkg.init_config()
if "--status" in arguments:
    apt_pkg.config.set("Dir::State::status", arguments["--status"])
apt_pkg.init_system()
cache = apt_pkg.Cache(apt.progress.base.OpProgress())
records = apt_pkg.PackageRecords(cache)

newest_first = functools.cmp_to_key(
    lambda a, b: apt_pkg.version_compare(b.ver_str, a.ver_str)
)

packages = []
for package in cache.packages:
    installed = package.current_ver
    if package.current_state != apt_pkg.CURSTATE_INSTALLED or installed is None:
        continue

    versions = []
    for version in sorted(package.version_list, key=newest_first):
        lists = []
        for entry in version.file_list:
            # Not dpkg's own list of what's installed.
            if entry[0].index_type != "Debian Package Index":
                continue
            records.lookup(entry)
            lists.append(
                [os.path.basename(entry[0].filename), records.source_pkg or package.name]
            )
        versions.append(
            {
                "version": version.ver_str,
                "order": apt_pkg.version_compare(version.ver_str, installed.ver_str),
                "lists": lists,
            }
        )

    packages.append(
        {
            "name": package.name,
            "arch": installed.arch,
            "version": installed.ver_str,
            "held": package.selected_state == apt_pkg.SELSTATE_HOLD,
            "versions": versions,
        }
    )

print(json.dumps({"packages": packages}))
