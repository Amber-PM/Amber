# AmberPM Docker image

The image is published at `ghcr.io/amber-pm/amber` for every release, starting with 1.8.0 (x86_64 only).

## Run
In a new folder:
```
mkdir data plugins
sudo chown -R 1000:1000 data plugins
docker run -it --name amber \
	-p 19132:19132/tcp -p 19132:19132/udp -p 20000:20000/udp \
	-e AMBER_NETHERNET_PORT=20000 -e AMBER_NETHERNET_PUBLIC_IP=<your public IP> \
	-v $PWD/data:/data -v $PWD/plugins:/plugins ghcr.io/amber-pm/amber
```

- For a specific version, add it to the image name, like `ghcr.io/amber-pm/amber:1.8.0`.
- Open the three ports in your firewall. On a local network, use the machine's local IP as the public IP.
- Use `-itd` to run it in the background, `docker attach amber` to open the console and `Ctrl p` `Ctrl q` to leave it.
- Files you add to `data` or `plugins` must belong to `1000:1000`.

## Ports
| Port | Used by |
|---|---|
| `19132/tcp` and `20000/udp` | Minecraft 26.50 and newer (NetherNet) |
| `19132/udp` | Older versions (RakNet) |

To change `19132`, change only the first number of both mappings, not `server.properties`.
To change `20000`, use the same number in both sides of the mapping and in `AMBER_NETHERNET_PORT`.

## Variables
| Variable | Use |
|---|---|
| `AMBER_NETHERNET_PORT` | UDP port for NetherNet |
| `AMBER_NETHERNET_PUBLIC_IP` | IP the players connect to |
| `POCKETMINE_ARGS` | Arguments for the server. Builds from `main` need `--settings.enable-dev-builds=1` |
| `POCKETMINE_PLUGINS` | Plugins to download from Poggit, like `PluginOne:1.2.3 PluginTwo`. Plugins you already have are not updated |

## Docker Desktop
On Windows and Mac every player arrives with the same internal IP, so `max-per-ip` rejects the fifth NetherNet player and an IP ban affects everyone.
Raise `network.nethernet.max-per-ip` in `data/pocketmine.yml`, or use Linux for a public server.

## Build it yourself
```
git clone https://github.com/Amber-PM/Amber.git
cd Amber
docker build --build-arg GIT_HASH=$(git rev-parse HEAD) -t amberpm -f docker/Dockerfile .
```
This makes a development build. For a release, check out its tag and add `--build-arg GIT_TAG=<tag>`.
