FROM postgres:17-alpine@sha256:84962f84a57fd2e6333de040999ad81cb6497e10bbf428579955fec06c5db325
RUN apk add --no-cache age
COPY docker/backup.sh /backup.sh
ENTRYPOINT ["/bin/sh", "/backup.sh"]
