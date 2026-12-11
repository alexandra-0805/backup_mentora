# The brain lists its tasks, and status shows nothing is trained yet.
$ tasks
expect: department
expect: screening
$ status
expect: fixture brain.json
expect: department  not trained yet (run: train department)
