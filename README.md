# Domain expiry dates for Kanboard

[![Tests](https://github.com/arabyhost/kanboard-domain-expiry/actions/workflows/tests.yml/badge.svg)](https://github.com/arabyhost/kanboard-domain-expiry/actions/workflows/tests.yml)

A [Kanboard](https://kanboard.org) plugin that keeps the due date of a task on the day its domain name expires. Write one task for each domain you look after, and the board shows which one is next. When a domain is renewed, its date moves on by itself.

- The date comes from the **domain's own registry**, over RDAP, the public service that replaced WHOIS. There is no account and no key, and no other service in between.
- It finds the domain in the task's title or reference: `example.com`, `Renew https://www.example.co.uk for Sara` and `جدد متجر.com` all work.
- The task's page shows the days left and the registrar, and warns when a domain is on hold, in redemption or about to be deleted.
- Kanboard's own rules and overdue notifications do the rest, as with any due date.
- English, Arabic and French.

## Requirements

Kanboard 1.2.40 or newer, able to open HTTPS connections to the internet. Every change is tested on a running Kanboard 1.2.40, 1.2.50 and the latest version.

## Install

Download `DomainExpiry-….zip` from the [latest release](https://github.com/arabyhost/kanboard-domain-expiry/releases/latest) and unpack it in Kanboard's `plugins` folder, so that you have `plugins/DomainExpiry/Plugin.php`.

## Set it up

Make a project for your domains, or use one you have. In its settings open **Automatic actions**, press **Add a new action** and choose *Set the due date to the day the domain name in the title expires*. Add it three times, once for each event:

| Event | What it does |
|---|---|
| Daily background job for tasks | reads the dates again, so that a renewal moves the date |
| Task creation | a new task has its date at once |
| Task modification | a corrected name gets its own date |

The rule asks for a number of days. With `0` the due date is the day the domain expires; with `30` it is 30 days earlier.

The first event needs Kanboard's daily job, see [its documentation](https://docs.kanboard.org/v1/admin/cronjob/).

Now write the tasks. **Add multiple tasks at the same time**, in the menu of a column, takes a whole list of domains, one on each line.

## Ideas

- *Move the task to another column when the due date is less than a certain number of days*, one of Kanboard's own rules, moves a domain to **Renew now** a month before.
- Assign each domain to the person who pays for it, and turn on overdue notifications.
- Link the task to the customer's project, so that its domain is not forgotten.

## Good to know

- The rule owns the due date. A date written by hand in a task with a domain goes back to the domain's date.
- Dates more than 90 days away are read again once a week, nearer ones once a day.
- Some registries publish no dates over RDAP: `.eg`, `.sa`, `.ae`, `.de` and `.io` are examples. The task's page says so, and its due date is left as you wrote it.
- Kanboard runs a project's rules for changes made by its members. A task that an administrator adds from outside waits for the daily job.
- When a registry does not answer, what is known stays and it is asked again the next time.
- A long list from slow registries is finished by the daily job, so that the page does not wait.
- What was read is kept with the task, as metadata named `domain_expiry`, which Kanboard's API can read too.

## Tests

`python3 tests/e2e.py latest` starts Kanboard in Docker with a stand-in for the registries, and works through its pages and API.

Made by [ArabyHost](https://arabyhost.com/en/), a web host and domain seller in Cairo. More ways to be told before a domain expires: [domain expiry monitoring](https://arabyhost.com/en/guides/domain-expiry-monitoring/).

MIT licence.
