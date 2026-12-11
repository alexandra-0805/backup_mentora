# train learns the department task; ask predicts the best department.
$ train department
expect: department: trained on 30 examples · 4 labels
expect: cross-check (leave-one-out)
expect: saved
$ ask department "I do QuickBooks bookkeeping, payroll and invoices" | head 1
expect: Bookkeeping & Tax
$ ask department "WordPress sites with HTML, CSS and JavaScript" | head 1
expect: Web Development
$ status
expect: department  trained
