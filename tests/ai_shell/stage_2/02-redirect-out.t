# > writes the output to a file instead of the screen; < reads a file as input.
$ echo written-to-file > out.txt ; echo marker
$ grep written < out.txt
expect: marker
expect: written-to-file
