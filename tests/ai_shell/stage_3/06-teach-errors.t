# teach checks the department name, and screening can't be taught by hand.
$ teach department Nowhere "some text"
expect: no department named ‘Nowhere’
$ teach screening approved "great applicant"
expect: can’t be taught by hand
$ teach department "Web Development"
expect: no text
