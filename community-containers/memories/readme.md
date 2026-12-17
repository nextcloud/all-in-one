## Memories
This container bundles the hardware-transcoding container of memories and auto-configures it for you.

> [!WARNING]
> This container uses the third-party image `radialapps/go-vod` with the `latest` tag and mounts the Nextcloud data directory and `NEXTCLOUD_MOUNT` read-only. It can therefore read the files of all Nextcloud users.

### Notes
- In order to actually enable the hardware transcoding, you need to add the following flag to AIO apart from adding this container: https://github.com/nextcloud/all-in-one#how-to-enable-hardware-acceleration-for-nextcloud
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Repository
https://github.com/pulsejet/memories

### Maintainer
https://github.com/pulsejet
