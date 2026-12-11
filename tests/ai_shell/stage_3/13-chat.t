# The chat task learns visitors' question topics from ai/brain/knowledge.php.
$ train chat
expect: chat: trained on
$ ask chat "who is the ceo of mentora" | head 1
expect: ceo
$ explain chat "how do I apply as an intern"
expect: apply (
$ teach chat about "some text"
expect: chat learns from ai/brain/knowledge.php
