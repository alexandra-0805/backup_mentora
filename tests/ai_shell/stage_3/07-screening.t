# screening learns from HR decisions and reads a whole application (@ID).
$ train screening
expect: screening: trained on 11 examples · 2 labels
$ ask screening @101 | head 1
expect: approved
$ ask screening @102 | head 1
expect: rejected
$ ask screening "a great applicant"
expect: use ask screening @ID
$ ask screening @999
expect: no application for applicant @999
