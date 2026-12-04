# Security

Please report a vulnerability privately through GitHub: open the repository's **Security** tab and choose **Report a vulnerability**. Don't open a public issue for it. We'll reply within two working days and tell you when a fix is released.

Fixes go into the latest release only, so upgrade to it.

This package is designed to send SkyLock only names from fixed lists, names that are already public (a package a public source carries, with its version), statuses, numbers and times (see "What it sends" in the README). Anything that could make it send more, such as an error message, a host, an address, a query, an environment value, a command argument, a process's command line, a file's name, the name or version of a package or a source that isn't public, or anything a user entered, counts as a vulnerability. So does anything that could make it run a command, or ask a dashboard's permission check as anyone but a visitor who isn't signed in.
