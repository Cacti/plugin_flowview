# Cacti Flow Service

This folder contains files for control plugin flowview services:
- flow-capture is for Linux OS with init.d
- flow-capture.service is for Linux OS with systemd
- flow-capture-freebsd and cacti-flow-capture are for FreeBSD system

# Features

The flowview collector is flow_collector.php, which runs under Cacti's PHP and
does not require the flow-tools binary package.

Add at least one Listener before you start the service, or it has nothing to
collect.

The service behaves like any other daemon:

* It runs one collector per enabled Listener, and relaunches one that dies.
* A SIGHUP reloads the Listeners: the collectors of disabled or deleted
  Listeners stop and release their ports, the others bind a changed address
  or port, and new or re-enabled Listeners start.  The Listeners page sends it
  when you save, enable, disable or delete a Listener, so a restart is not
  needed.  `systemctl reload flow-capture` or `/etc/init.d/flow-capture reload`
  sends it too.
* A SIGTERM stops it and its collectors.

# Installation

## Init.d Based Systems

* First, copy the flow-capture file into /etc/init.d/

* Then, run 'chkconfig --add flow-capture

* Then, edit /etc/init.d/flow-capture and ensure the cacti_base variable is set
  properly and the $webuser variable is set correctly per your operating system.

* Lastly, run:
  ```
  /etc/init.d/flow-capture start
  ```

This will start the service in the background, as the web user.  It also takes
`stop`, `restart`, `reload` and `status`.

## SystemD Based Systems

* First, copy the file flow-capture.service into /etc/systemd/system

* Then, edit the file and ensure that the path to the flow-capture script is
  accurate and the user account matches that of the Web Server.  This second
  point is pretty important.  An older copy of the file that runs
  `flow-capture --systemd` keeps working; `--systemd` is the same as
  `--foreground`.

* Then, run 'systemctl daemon-reload'

* Then, run 'systemctl enable flow-capture'

* Lastly, run:
  ```
  systemctl start flow-capture
  ```

  followed by:
  ```
  systemctl status flow-capture
  ```

To verify that the service is actually running as expected.

## FreeBSD

* First, copy the cacti-flow-capture file into /usr/local/etc/rc.d

* Then, edit /etc/rc.conf and add these lines, maybe change 'cacti' to correct user:
    cacti_flow_collector_enable="YES"
    cacti_flow_collector_user="cacti"
    cacti_flow_collector_args="/usr/local/share/cacti/plugins/flowview/service/flow-capture-freebsd"

* Lastly, run:
  ```
  /usr/local/etc/rc.d/cacti-flow-capture start
  ```

  followed by:
  ```
  /usr/local/etc/rc.d/cacti-flow-capture status
  ```

To verify that the service is actually running as expected.

-----------------------------------------------
Copyright (c) 2004-2025 - The Cacti Group, Inc.
