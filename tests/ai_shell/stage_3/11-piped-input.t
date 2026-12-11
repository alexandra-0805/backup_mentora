# ask and teach read piped input or a file when no text is given.
$ train all > trained.txt
$ echo "QuickBooks bookkeeping" | ask department | head 1
expect: Bookkeeping & Tax
$ echo "html css javascript" > resume.txt ; ask department < resume.txt | head 1
expect: Web Development
$ echo "Canva graphics and Facebook ads" | teach department "Digital Marketing"
expect: t1: Digital Marketing
