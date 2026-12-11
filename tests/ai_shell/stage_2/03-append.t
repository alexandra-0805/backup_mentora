# >> adds to a file; > replaces it.
$ echo one > f.txt ; echo two >> f.txt
$ head 5 < f.txt
expect: one
expect: two
$ echo three > f.txt ; echo --- ; head < f.txt
expect: ---
expect: three
