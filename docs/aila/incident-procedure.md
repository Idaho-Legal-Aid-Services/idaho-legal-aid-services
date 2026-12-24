# When the chat says something harmful or wrong

This is the procedure for the site assistant (Aila). The short version is on
the switch page itself, `/admin/config/ilas/site-assistant/switch`, next to
the button. Site errors that have nothing to do with what the chat *says* are
in [`docs/incident-runbook.md`](../incident-runbook.md).

## What counts as an incident

- The chat gave wrong legal information that someone could act on: a wrong
  deadline, a wrong form, "you don't need to go to court".
- It answered someone in crisis or danger without giving the emergency numbers.
- It showed one visitor's details to another, or stored details it should have
  removed.
- It said something offensive, or was made to say something by a visitor.
- Many safety replies in a short time, for no reason you know of.

## Who decides

The site lead decides to turn the chat off and to turn it back on. Any other
administrator who sees one of the things above and cannot reach the site lead
turns it off first and tells them afterwards. **If in doubt, turn it off.** It
costs little: visitors still get the Legal Advice Line, the application page
and the emergency numbers.

## 1. Turn it off

| Way | How |
| --- | --- |
| Admin page | `/admin/config/ilas/site-assistant/switch`, then **Turn the chat off** |
| Command line | `terminus remote:drush idaho-legal-aid-services.live -- ilas:chat-off --reason="..."` |

It works on the next message any visitor sends. There is no deploy and no
cache clear, and later deploys do not turn it back on. The reason is shown on
the page and in the alert email, so leave out names and case details.

While it is off:

- Every message gets the same fixed reply. The message is not read, searched,
  sent to an outside service or stored; it is only counted ("Messages While
  the Chat Was Off" on `/admin/reports/ilas-assistant`).
- The chat button stays on the pages. Pages are cached for up to a day, so
  hiding it could not be relied on.
- The alert addresses get an email when it goes off, and a reminder once a day
  until it is back on.
- The two read-only addresses `/assistant/api/suggest` and
  `/assistant/api/faq` keep working. They return published pages only, and the
  chat window does not use them.

To check: send any message in the chat on the live site, or run
`ilas:chat-status` the same way as the command above.

## 2. Save the evidence

Do this the same day. Conversations are deleted 30 days after their last
message.

1. Open the conversation under
   `/admin/reports/ilas-assistant/governance/conversations` and print the page
   to PDF. Common personal details are removed before a conversation is
   stored, but not every one can be recognised: read it before you share it.
2. If a visitor sent a screenshot or an email, keep the original.
3. Write down the time, what was asked, what was answered, and the address of
   the page the chat was on.
4. For a serious incident, make a backup of the live site in the Pantheon
   dashboard and choose the longest time to keep it.

Keep all of this where client information is kept. Never put it in GitHub:
this repository is public.

## 3. Tell the site lead

Tell the site lead at once about anything on the list above, whether or not
the chat is already off. The site lead decides who else needs to know, who
contacts the visitor if they left a way to reach them, and what they are told.

## 4. Fix it, then turn it back on

1. Ask the same question on the test site and confirm the wrong answer
   appears there too.
2. Fix the cause and add a test that fails without the fix.
3. Release it. The chat stays off through the deploy.
4. Ask the same question on the test site again. Live itself gives the fixed
   reply until the chat is turned back on.
5. Turn the chat back on (the same page, or `ilas:chat-on`), ask the question
   once on the live site, and read the answer.
6. Write down what happened, how long the chat was off and what changed.

## Alert emails

The addresses are saved on the switch page and are used only on the
environment they were entered on, so a copy of the live database on dev or
test emails nobody. An email is sent when:

- the chat gives several safety replies (crisis, emergency or refusal) in a
  short time. The numbers are `safety_alerting` in
  `config/ilas_site_assistant.settings.yml`: at least `threshold` replies in
  `window_hours`, at most one email every `cooldown_minutes`. Cron checks this.
- the chat is turned off or on, and once a day while it is off.

The emails carry counts and reason codes, never message text. **Send a test
email** on the page shows whether they arrive.

## Turning off only the language model

If the chat's written answers are the problem and its fixed replies and search
results are fine, there are two smaller switches. See "Rollback" under
TOVR-18 in [`runbook.md`](runbook.md).
