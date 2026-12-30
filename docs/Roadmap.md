[فارسی](fa/Roadmap.md)

# Roadmap

What is planned and not in the code yet. No dates are promised, and the order is rough. What the product does today is
the rest of this wiki ([Home](Home.md)), and what each version brought is [Releases](Releases.md). To propose something,
open an issue; to build one of these, start at [Contributing](Contributing.md).

## Foundation

- **Times past 2038**: the time columns moved from `TIMESTAMP` to `DATETIME`, by an upgrade that keeps them in UTC.
  MySQL's `TIMESTAMP` ends at 2038-01-19, so until then a purchase, a renewal, extra time, a prize, days given or an
  agent's term that would end later is refused with a message naming the last day
  ([Database](Database.md#time-and-the-2038-bound)).
- **PostgreSQL**, as a database driver: the sequences after a rebuild and a search that ignores case are what it needs.
- **Docker compose** for development.

## Customers and shops

- **The connectors' and gateways' reading of answers, tried on live services**: it is tested against recorded
  descriptions and stand-ins alone ([Servers](Servers.md)). Reports from shops that run them are welcome.
- **A subscription link of the shop's own** (`/sub/{uuid}`): today customers get the panel's.
- **Tutorials**: the main shop's shown in agents' shops as they are, without a copy of them, and tutorials of a plan's
  own ([Tutorials](Tutorials.md)).
- **An AI assistant** for support.

## Panels and operations

- **An activity log** in the panels: who changed what. Today it is in the log file and on the rows themselves.
- **The uploads in a backup** (`storage/uploads/`), for moving to another host in one step
  ([Backups](Backups.md#moving-to-another-host)).

## More connectors and gateways

- **More WireGuard panels.** WGDashboard and wg-easy are connected, and so are W-UI, Zagros, VPN-UI and Eylandoo, which
  have WireGuard beside other protocols ([Servers](Servers.md#the-connectors)); another with an HTTP API that sets each
  user's terms may already do as a «پنل سفارشی» ([Custom panel](Custom-Panel.md)).
- **More coins and networks straight to the owner's wallet.** Tether and GRAM on TON, Tether and TRX on TRON, and Tether
  on BNB Smart Chain are taken without a gateway ([Payment methods](Payment-Methods.md#straight-to-your-own-wallet)).

A connector, a gateway or a database is a driver: one class and its registration ([Drivers](Drivers.md)).
