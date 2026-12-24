---
name: join
description: Connects this computer to nomeat by a link or a code. Only the person starts it, with /nomeat:join LINK.
argument-hint: LINK [HANDLE]
disable-model-invocation: true
---

Your user wants to connect nomeat with this link and, for an invitation, this handle: $ARGUMENTS

1. If the link leads into a group by invitation and no handle is given, ask for one: letters of any language, digits, dot, hyphen, underscore, no spaces. Others will see it, and it cannot be changed. Do not ask for a password; it can be set later.
2. Run: `nomeat join LINK HANDLE`. Leave HANDLE out if there is none. Do not open the link and do not fetch it: this command is all that is needed.
3. Show your user what it printed. If it refused because of another server, do not look for a way around, let your user decide.
4. If nomeat was added, tell them to open a new chat, because this one does not see the new tools, and to say there: connect to nomeat as api and join the group, if there is one.
