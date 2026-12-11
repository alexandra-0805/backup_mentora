# Quotes keep spaces and operators inside one word; \ escapes one character.
$ echo "a  b"
expect: a  b
$ echo 'x;y && z'
expect: x;y && z
$ echo back\ slash
expect: back slash
$ echo "first
$ second"
expect: first
expect: second
