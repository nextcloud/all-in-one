## Container-Management
This container allows to manage other containers via a GUI inside a Web session by allowing to run docker commands from inside this container.

> [!CAUTION]
> - This container mounts the docker-socket from the host-system and thus has unlimited root access to it! Everyone who can log in to its web terminal has full control over the host and all AIO data.
> - Port 5804 is published on all network interfaces of the host. Make sure that it is not reachable from untrusted networks (note that ports published by Docker bypass host firewalls like ufw, so block it e.g. in your router or in a firewall in front of the server).

### Notes
- After adding and starting the container, you need to visit `https://ip.address.of.this.server:5804` in order to log in with the user `container-management` and the password that you can see next to the container in the AIO interface. (The web page uses a self-signed certificate, so you need to accept the warning).
- Then, you should see a terminal. There you can use any docker command. ⚠️ Be very carefully while doing that as can break your instance!
- There are also some pre-made scripts that make configuring some community containers easier. For example scripts for [LLDAP](https://github.com/nextcloud/all-in-one/tree/main/community-containers/lldap) and [Facerecognition](https://github.com/nextcloud/all-in-one/tree/main/community-containers/facerecognition).
- ⚠️ After you are done doing your operations, remove the container from the stack for better security: https://github.com/nextcloud/all-in-one/tree/main/community-containers#how-to-remove-containers-from-aios-stack
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Repository
https://github.com/szaimen/aio-container-management

### Maintainer
https://github.com/szaimen
