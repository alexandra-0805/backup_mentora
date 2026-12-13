# department tries the embedding network next to Naive Bayes, keeps the one right more often, and says which.
$ train department
expect: kept:
expect: log loss
$ status | grep department
expect: on unseen examples
$ eval department
expect: kept:
# The chat stays Naive Bayes (its answer thresholds are tuned to it).
$ train chat
expect: model: naive bayes
# Short word pieces are ignored: unknown words don't become a confident guess.
$ ask department "zzqx wvvy"
expect: nothing in that is familiar
