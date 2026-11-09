#!/bin/sh
# SeaweedFS with its S3 gateway, one identity: the keys of .env.media. Without them
# the storage does not start: an S3 open to anyone is never the default.
set -eu
: "${MEDIA_S3_ACCESS_KEY:?MEDIA_S3_ACCESS_KEY is missing: run scripts/first-start.sh}"
: "${MEDIA_S3_SECRET_KEY:?MEDIA_S3_SECRET_KEY is missing: run scripts/first-start.sh}"
umask 077
cat > /tmp/s3.json <<JSON
{"identities":[{"name":"agent-formation","credentials":[{"accessKey":"${MEDIA_S3_ACCESS_KEY}","secretKey":"${MEDIA_S3_SECRET_KEY}"}],"actions":["Admin","Read","List","Tagging","Write"]}]}
JSON
exec weed server -dir=/data -ip.bind=0.0.0.0 -master.volumeSizeLimitMB=1024 -volume.max=0 -s3 -s3.port=8333 -s3.config=/tmp/s3.json
