# teach adds an example, train learns it, forget removes it.
$ train department > trained.txt
$ ask department shopify liquid themes
expect: nothing in that is familiar to the department brain yet
$ teach department "Web Development" "Shopify store setup and Liquid themes"
expect: t1: Web Development
$ data department --list | grep t1
expect: Shopify store setup
$ train department > trained.txt && ask department shopify liquid themes | head 1
expect: Web Development
$ forget t1
expect: forgot t1
$ data department --list | grep -i shopify ; echo status $?
expect: status 1
