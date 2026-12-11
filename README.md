Fast Panel Server Stats: a one-file hardware report for your server

Fast_Panel_server_stats.php writes a plain-text report about the server it runs on, called server_stats_<date>_<time>.txt, in the same folder as the script. The report covers:

- the operating system and uptime
- the CPU: model, cores and how busy it is right now, including how much time the host steals from your VPS
- memory and swap
- every disk: space used and free, drive type, and read/write speed
- network traffic per interface
- PHP's version and limits, plus the Apache, nginx, MariaDB and Node versions
- the 10 busiest programs

You don't need to set anything up, and it doesn't care how your folders are laid out. It leaves out IP and MAC addresses, so the .txt is safe to share.

How to run it with the FASTPANEL Scheduler

1. Upload server_stats.php to a folder on your site with File Manager or WinSCP. A folder outside your public web root is best, so nobody can download the report from your site.
2. Note the folder's full path. In FASTPANEL it looks like /var/www/SITEUSER/data/www/DOMAIN, plus any subfolder you put it in. Your site user and domain are on your site's card.
3. In FASTPANEL go to Management, then Scheduler, and add a new task.
4. Set User to your site's user (the same SITEUSER as in the path).
5. For the command, enter this line, with your own path in place of the example:
   php /var/www/SITEUSER/data/www/DOMAIN/server_stats.php
6. Give the task a name such as "Server Stats". It only needs to run when you want a report, so you can give it a rare schedule such as once a month and start it yourself with its run button whenever you need one.
7. Run it, wait a few seconds, then refresh the folder. The new server_stats_...txt is your report. The Scheduler won't show any output, and that's normal.

If the task does nothing, your server may not have a plain php command. Use one of FASTPANEL's own PHP versions instead, such as /opt/php84/bin/php or /opt/php83/bin/php. The folders inside /opt show which ones you have.

Opening the script from a browser is turned off on purpose, because anyone who found the address could read your server's details. To allow it, put a long secret in WEB_KEY at the top of the file and open it with ?key= followed by that secret. The browser report is usually shorter, because a website's PHP often isn't allowed to read the system files. The Scheduler is the better way.

What it runs on

- PHP: 7.0 or newer, including every version FASTPANEL currently offers (7.x, 8.0 to 8.4). It was tested on PHP 8.3.
- FASTPANEL: any current version with the Scheduler, on any Linux it supports (Ubuntu, Debian, AlmaLinux, Rocky).
- Other panels: it isn't tied to FASTPANEL. It works on any Linux server with a scheduled task or a terminal, Plesk and cPanel included.
- Windows: it won't work on a Windows server, because it reads Linux's own system files.
