# Variables work in brain commands.
$ task=department
$ train $task > trained.txt && ask $task "html css" | head 1
expect: Web Development
