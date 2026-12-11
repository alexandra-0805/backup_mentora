# An unset variable outside quotes disappears; inside quotes it's an empty word.
$ echo a $nothing b
expect: a b
$ echo "[$nothing]"
expect: []
