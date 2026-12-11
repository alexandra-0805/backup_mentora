# train all trains every task and writes a report file.
$ train all > report.txt ; echo status $?
expect: status 0
$ grep trained < report.txt
expect: department: trained
expect: screening: trained
