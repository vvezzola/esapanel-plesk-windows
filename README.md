# Esapanel for Plesk on Windows

The Plesk extension of [Esapanel](https://esapanel.com) for **Plesk on Windows**: it connects a Plesk server to an Esapanel, so that the subscriptions of Plesk get the services of the Esapanel.

It starts from [esapanel-plesk](https://github.com/vvezzola/esapanel-plesk), the extension for Plesk on Linux, and changes what Plesk on Windows does differently. The secondary DNS works with the zone transfers (AXFR) and notifications (NOTIFY) of Microsoft DNS Server: Plesk's own Slave DNS Manager needs BIND and does not work there.

**Status: in development, not ready for use.** Known differences from Linux, still to handle:

- Microsoft DNS has no list of transfer addresses for the whole server: a zone can be transferred only by the addresses of its own **AXFR records**, and its changes are notified to those addresses, not to the name servers of its NS records. The list of **Tools & Settings › DNS Template › Transfer Restrictions** only fills the AXFR records of the zones created after it; the XML API refuses `dns/get_acl`, and `server_dns --update-server -add-acl` needs a recursion setting (it refuses `localnets`) and does not reach the zones that exist. So the extension adds, zone by zone, an AXFR record with each address of the secondary, and removes only the records it added (seen on Plesk 18.0.83);
- the PHP of Plesk on Windows trusts only its own file of certificate authorities (`C:\Program Files (x86)\Plesk\admin\conf\cacert.pem`), not the store of Windows: an Esapanel with a public certificate works; a test Esapanel with a self-signed one works only with its certificate added to that file;
- Plesk on Windows answers an empty list (no subscriptions, no domains) with a result without an id: it is read as none;
- the scheduler of Plesk on Windows takes no steps in a schedule: `*/5` becomes a task run every hour, so the minutes are written one by one (seen on Plesk 18.0.83).

## What it does

- One extension for every module of Esapanel. It shows only the services that the connected Esapanel offers, and nothing is switched on until the administrator of Plesk activates it.
- One reseller in the Esapanel for each Plesk server: the customers, resellers and subscriptions of Plesk follow under it, with the service plans of Plesk linked, module by module, to the plans of Esapanel.
- It needs an Esapanel with a Provider licence.

The modules come one at a time:

| Module | What it does in Plesk | State |
|---|---|---|
| NSP (Name Server) | Secondary DNS for the domains the administrator chooses | ready to try |
| WFP (Web File) | The FTP storage of a subscription, over FTPS, set to an account of the Esapanel | planned |

## Connect an Esapanel

1. In the Esapanel, the administrator creates a **reseller for the Plesk server** with a reseller plan (without it the reseller can have no customers; the factory plan **NSP Reseller Unlimited** suits a server with many of them) and the client plans to link, and an **API account of that reseller** with the role **Hosting panel** and the address of the Plesk server in its allowed addresses, then its key. Every Plesk server has its own reseller: never connect two servers with the same one.
2. In Plesk, open **Extensions › Esapanel › Connect an Esapanel** and write the address of the Esapanel and the key. The key is kept encrypted.
3. The extension shows the modules that Esapanel offers: activate those to use.
4. For each module activated, link the service plans of Plesk, those of the administrator and those of the resellers, to the plans of the Esapanel that have the module.

Linking a plan tells which plan a subscription gets, not who gets it: a subscription of Plesk has its subscription in the Esapanel only when it uses the module. For NSP, when one of its zones has an NS record with the name of the secondary.

A subscription of Plesk has one subscription in the Esapanel for each plan linked: with one plan for NSP and another for WFP it has two, under the same customer, and each module can be switched off on its own. The same plan linked for two modules is one subscription.

Esapanel is also in the menu of the administrator of Plesk, under **Links to Additional Services**.

From then on, every 5 minutes (or with **Synchronize now**):

- a subscription of Plesk that uses an active module gets its subscription in the Esapanel, with the plan linked for it. Every customer and every reseller of Plesk with such a subscription becomes a customer of the reseller of the server, with its own subscriptions; the customers of a reseller of Plesk are customers of their own, apart from it;
- a customer of Plesk with the email of a customer the reseller of the server already has waits for the choice of the administrator: link it to that customer, or create a new one;
- a subscription that no longer uses the module is suspended in the Esapanel after a day, and comes back when it uses it again;
- what the administrator of the Esapanel suspended or disabled there stays so; a subscription deleted there is made again only while its module is used;
- suspension follows Plesk both ways; a subscription removed from Plesk, or, while the module is active, moved to a plan no longer linked, is only suspended in the Esapanel, and its data stay until it is deleted there;
- names and emails changed in Plesk change in the Esapanel.

New customers cannot sign in to the Esapanel unless the setting **Customers can sign in to the Esapanel** is on: then they receive an email to choose their password.

The subscriptions of the administrator of Plesk become own subscriptions of the reseller of the server (Esapanel 1.1 or later).

An Esapanel connected before version 0.4.0, with an account of its administrator, no longer works, for the customers and for the secondary DNS: delete there the customers and subscriptions the extension created, disconnect it and connect it again with the account of the reseller. Otherwise the old ones stay active beside the new ones.

The plans linked before version 0.5.0 are kept, each under the modules it has, with the subscriptions already created. While the module is active, those that do not use it, for NSP without a zone with the NS record of the secondary, are suspended a day after the first synchronization that knows the name of the secondary.

## Secondary DNS (NSP)

For the subscriptions whose service plan is linked to a plan of the Esapanel with NSP. It needs an Esapanel 1.1 or later, which tells the name of its secondary.

1. Open **Extensions › Esapanel › Secondary DNS (NSP)**: one row for each Esapanel connected that offers it, with its secondary and the number of its domains. Click a row, then activate it. Nothing is changed in Plesk until a zone goes on the secondary.
2. A zone goes on the secondary when it has an **NS record with the name of the secondary**, Plesk serves it as primary and its subscription has a plan of the Esapanel with the service: subscriptions, added domains, subdomains with a zone of their own and domain aliases. Add the record to the DNS template of Plesk for every new domain, or to the zones one by one; the customers can add it to their own zones too. When a zone goes on the secondary the extension adds to it an AXFR record with each address of the secondary (for a domain alias, to its domain): Microsoft DNS then lets the secondary transfer the zone and notifies it of every change. An AXFR record already there, put by the administrator or for another secondary, is left alone.
3. Every 5 minutes the extension reads the zones and sends to the Esapanel the list of each subscription when it changed (zones or their addresses: those of the Plesk server, also for a domain whose site is elsewhere); a list with refused zones goes again after 15 minutes, any other once a day. A zone whose NS record goes away leaves the secondary after a day, so that a DNS template applied by mistake does not empty it; a domain deleted in Plesk, or of a subscription that loses the service, leaves at once.
4. The page of a secondary lists its zones with their state, the zones the Esapanel refused and why, those leaving, the zones that name the secondary but whose plan has no Secondary DNS, the domains of subscriptions with the service without the NS record, and the zones that name another name server of that Esapanel which does not receive the zones from this Plesk.

The zones are never passed on from an Esapanel to its paired secondaries: every Esapanel whose name servers the zones name must be connected directly, each with its own connection.

**Deactivate the secondary DNS** asks whether to leave the zones on the secondary and the subscriptions active, or to withdraw the zones and suspend the subscriptions used only for this module; the AXFR records the extension added go away, and only those. Activated again, the zones that name the secondary go back on it. Removing the extension takes those records away too, and stops if Plesk does not let them go.

## Requirements

- Plesk Obsidian 18.0.61 or later, on Windows Server, with Microsoft DNS Server. For Plesk on Linux use [esapanel-plesk](https://github.com/vvezzola/esapanel-plesk).
- An Esapanel with a Provider licence and the modules to use.

## Install

Build the archive (on any machine with `zip`), copy it to the Plesk server and install it there from a command prompt:

```sh
scripts/build.sh
```

```bat
"%plesk_bin%\extension.exe" --install esapanel-plesk-windows-<version>.zip
```

## Tests

The parts that do not need Plesk have their tests, run with PHP 8.1 or later:

```sh
php tests/run.php
```

## Licence

MIT, see [LICENSE](LICENSE).
