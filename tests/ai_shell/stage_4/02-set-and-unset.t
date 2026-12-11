# set and unset manage variables; ${name} marks where a name ends.
$ set color=blue ; echo ${color}ish
expect: blueish
$ unset color ; echo [$color]
expect: []
$ set
expect: PS1=mentora> 
$ set 9lives
expect: set: ‘9lives’ isn’t NAME=VALUE
