# HTML test email

Run `action_describe` for `mail.test`, then use `action_start` with the project,
`recipient`, `subject`, `html_path`, and optional `text_path`. Select the exact
`deployment_id` if the project has multiple deployments. Poll `job_status` and
read the JSON receipt in `job_output`.

The central host starts the private `devmcp-mail-test.socket` if the existing
`/etc/devmcp/job-mail.json` exists. Set its optional `test_recipients` array to
the exact allowed addresses. The existing job notification recipient is used
when the array is absent. The sender and SMTPS authentication come from the
same configuration. The socket accepts at most one attempt per 15 seconds and
five per rolling five minutes across projects. Each UTF-8 mail part is limited
to 16 KiB, matching the remote workspace reader.

For managed remote workspaces the central worker requests the files from the
selected agent and refuses truncated reads. The mail body is sent as
`multipart/alternative` with the original HTML and either the provided text
file or generated plain text. A confirmed SMTP receipt includes the Message-ID.
An interrupted attempt is recorded before contacting SMTP and is never sent
again automatically. Read the actual message in each client to verify delivery
and rendering.

The Incograin gallery is maintained at
`public/email/gallery.html` in the `incograin-bootstrap` project.
