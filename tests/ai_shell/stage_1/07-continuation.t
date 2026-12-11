# A trailing \ joins the next line; a trailing && waits for the rest of the list.
$ echo one \
$ two
expect: one two
$ true &&
$ echo continued
expect: continued
