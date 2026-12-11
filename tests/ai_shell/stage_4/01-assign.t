# NAME=VALUE sets a variable; "..." expands it, '...' doesn't.
$ name=Mentora
$ echo "hello $name"
expect: hello Mentora
$ echo 'hello $name'
expect: hello $name
