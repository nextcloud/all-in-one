# Dnsmasq (Local DNS) community container

This container runs [dnsmasq](https://thekelleys.org.uk/dnsmasq/doc.html) pre-configured to resolve your Nextcloud domain (`NC_DOMAIN`) to the server's local LAN IP address.

## Why is this needed?

By default, all devices on your LAN reach Nextcloud via the public internet (or require hairpin NAT on your router). With this container, LAN clients can resolve `NC_DOMAIN` directly to the server's private LAN IP, making local access faster and independent of your internet connection.

This container is automatically enabled when you register a deSEC domain through the AIO interface.

> [!WARNING]
> This container uses the host network and answers DNS queries on port 53 of the server's primary IP address, which is detected via the default route. On a server with a public IP address (e.g. a VPS), this is the public IP address, so the container acts as an open DNS resolver for the whole internet that can be abused e.g. for DNS amplification attacks. If your server has a public IP address, block port 53 (tcp and udp) in your firewall or remove this container from the AIO stack.

## How it works

On startup the container:
1. Detects the server's primary LAN IP address automatically. ⚠️ This only works on a native Linux host. On Docker Desktop (Windows/macOS) the container runs inside Docker's Linux VM, so "host network mode" does not reach the real host LAN and the detected IP will not be the machine's actual LAN IP. You can overwrite the detected IP via `AIO_EXTRA_HOSTS`, see [Docker Desktop (Windows/macOS)](#docker-desktop-windowsmacos).
2. Configures dnsmasq to resolve `NC_DOMAIN` (and all its subdomains) to that IP.
3. Forwards all other DNS queries to the upstream nameservers from the host's `/etc/resolv.conf`.
4. Listens only on the LAN interface to avoid conflicts with any system DNS resolver (e.g. `systemd-resolved`).

## Required router configuration

⚠️ **You must change your router's DHCP settings** for this to take effect for LAN clients:

Set the **DNS server** handed out by DHCP to the **local IP address of this server** (the same IP that is printed in the container logs on startup). After saving the change, LAN devices need to renew their DHCP lease (or be rebooted) before the new DNS setting takes effect.

Most routers expose this under **DHCP settings → Primary DNS** or **LAN → DNS Server**.

## Notes

- The automatic LAN IP detection (and host-network port 53 binding) only works on a native **Linux** host. It does **not** work on **Docker Desktop** (Windows/macOS), where containers run inside a Linux VM that is isolated from the real host LAN. See [Docker Desktop (Windows/macOS)](#docker-desktop-windowsmacos) how to overwrite the detected IP.
- This container should only be used in home networks as on public servers this might cause a security risk exposing a dns server publicly
- This container is incompatible with the pi-hole community container as both need ports 53 to work correctly. Do not enable both at the same time!
- The container runs in **host network mode** so it can bind directly to port 53 on the LAN interface. No additional port-forwarding is required.
- IPv6 addresses are not handled by this container; extend the dnsmasq configuration manually if needed.
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Docker Desktop (Windows/macOS)

On Docker Desktop, the automatically detected IP address is the one of Docker's Linux VM instead of the machine's LAN IP. You can overwrite it with the `AIO_EXTRA_HOSTS` environment variable: add e.g. `--env AIO_EXTRA_HOSTS=<your-nextcloud-domain>:192.168.1.50` (with the LAN IP of the machine that runs Docker Desktop) to the docker run command of the mastercontainer (before the last line `ghcr.io/nextcloud-releases/all-in-one:latest`) and recreate the mastercontainer. dnsmasq then resolves your domain to this IP for LAN clients, and the other AIO containers reach Nextcloud via this IP as well. Loopback and docker bridge addresses (like `host-gateway` on Linux) are ignored by dnsmasq. See [How to overwrite the local DNS resolution for some domains or add extra hosts to the containers?](https://github.com/nextcloud/all-in-one#how-to-overwrite-the-local-dns-resolution-for-some-domains-or-add-extra-hosts-to-the-containers) for details about the variable.

### Repository
https://github.com/szaimen/aio-dnsmasq

### Maintainer
https://github.com/szaimen
