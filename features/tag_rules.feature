Feature: Tag rules fill the email settings
  In order to export designs that are ready to send, as duplicating an old email used to be
  As a marketer
  I want rules that give the From name, From address, Reply-To address, category and segments of a design tag

  Background:
    Given the shared secret is "current-secret"
    And the import user is "admin"
    And a design 1234567 named "Spring offer" with a working unsubscribe link
    And the email category "Press" exists

  Scenario: A new email gets the settings of the rule for its tag
    Given a tag rule for "pr" in any language gives the From name "Press team", the From address "press@example.com", the Reply-To address "reply@example.com" and the category "Press"
    And the design has the tag "PR"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email From name is "Press team"
    And the email From address is "press@example.com"
    And the email Reply-To address is "reply@example.com"
    And the email category is "Press"

  Scenario: A rule for the design language wins setting by setting
    Given a tag rule for "pr" in any language gives the From name "Press team" and the From address "press@example.com"
    And a tag rule for "pr" in "es" gives the From name "Equipo de prensa"
    And the design has the tag "pr" and the lang "es"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email From name is "Equipo de prensa"
    And the email From address is "press@example.com"

  Scenario: A rule for a language applies to that language with a region
    Given a tag rule for "pr" in "pt" gives the From name "Imprensa"
    And the design has the tag "pr" and the lang "pt-BR"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email From name is "Imprensa"

  Scenario: Settings of two tags combine
    Given a tag rule for "news" in any language gives the category "Press"
    And a tag rule for "sender" in any language gives the From name "Ana"
    And the design has the tags "news" and "sender"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email From name is "Ana"
    And the email category is "Press"

  Scenario: Two tags that disagree leave the setting empty and flag the email
    Given a tag rule for "pr" in any language gives the From name "Press team"
    And a tag rule for "news" in any language gives the From name "Newsletter"
    And the design has the tags "pr" and "news"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email has no From name
    And the email name starts with "[FIX EMAIL]"
    And the email description says the tag rules for news and pr disagree on the From name

  Scenario: A language rule of one tag does not win over another tag's rule
    Given a tag rule for "news" in any language gives the From name "Newsletter"
    And a tag rule for "pr" in "es" gives the From name "Prensa"
    And the design has the tags "news" and "pr" and the lang "es"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email has no From name
    And the email name starts with "[FIX EMAIL]"
    And the email description says the tag rules for news and pr disagree on the From name

  Scenario: A wrong tag fixed in RGE Studio fixes the email
    Given a tag rule for "pr" in any language gives the From name "Press team" and the From address "press@example.com"
    And a tag rule for "news" in any language gives the From name "Newsletter"
    And RGE Studio sent the design with the tag "pr" and the secret "current-secret"
    When the design tag changes to "news"
    And RGE Studio sends the design with the secret "current-secret"
    Then the webhook answers 200 with the result "updated"
    And the email From name is "Newsletter"
    And the email has no From address

  Scenario: A setting changed by hand in Mautic stays
    Given a tag rule for "pr" in any language gives the Reply-To address "reply@example.com"
    And RGE Studio sent the design with the tag "pr" and the secret "current-secret"
    And someone changed the email Reply-To address to "typed@example.com" in Mautic
    When the design subject changes to "New subject"
    And RGE Studio sends the design with the secret "current-secret"
    Then the email Reply-To address is "typed@example.com"

  Scenario: A category that cannot be used is flagged
    Given a tag rule for "pr" in any language gives a category that was deleted
    And the design has the tag "pr"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email has no category
    And the email name starts with "[FIX EMAIL]"

  Scenario: Rules for one tag give each language its own segments
    Given the segments "Affiliates DE" and "Affiliates ES" exist
    And a tag rule for "affiliates" in "de" gives the segment "Affiliates DE"
    And a tag rule for "affiliates" in "es" gives the segment "Affiliates ES"
    And the design has the tag "affiliates" and the lang "de"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email is a segment email
    And the email segments are "Affiliates DE"

  Scenario: Segments changed by hand in Mautic stay
    Given the segments "Affiliates DE" and "Typed in Mautic" exist
    And a tag rule for "affiliates" in any language gives the segment "Affiliates DE"
    And RGE Studio sent the design with the tag "affiliates" and the secret "current-secret"
    And someone changed the email segments to "Typed in Mautic" in Mautic
    When the design subject changes to "New subject"
    And RGE Studio sends the design with the secret "current-secret"
    Then the email segments are "Typed in Mautic"

  Scenario: A category emptied by hand stays empty when it is deleted later
    Given the email category "News" exists
    And a tag rule for "pr" in any language gives the category "Press"
    And RGE Studio sent the design with the tags "pr" and "mautic-campaign" and the secret "current-secret"
    And someone emptied the email category in Mautic
    And someone deleted the category "Press" in Mautic
    And the tag rule for "pr" now gives the category "News"
    When the design subject changes to "New subject"
    And RGE Studio sends the design with the secret "current-secret"
    Then the email has no category

  Scenario: A segment removed by hand stays removed when it is deleted later
    Given the segments "Affiliates DE", "Affiliates AT" and "Affiliates CH" exist
    And a tag rule for "affiliates" in any language gives the segments "Affiliates DE" and "Affiliates AT"
    And RGE Studio sent the design with the tag "affiliates" and the secret "current-secret"
    And someone changed the email segments to "Affiliates DE" in Mautic
    And someone deleted the segment "Affiliates AT" in Mautic
    And the tag rule for "affiliates" now gives the segments "Affiliates DE" and "Affiliates CH"
    When the design subject changes to "New subject"
    And RGE Studio sends the design with the secret "current-secret"
    Then the email segments are "Affiliates DE"

  Scenario: A deleted segment is replaced in an email nobody edited
    Given the segments "Affiliates DE" and "Affiliates CH" exist
    And a tag rule for "affiliates" in any language gives the segment "Affiliates DE"
    And RGE Studio sent the design with the tag "affiliates" and the secret "current-secret"
    And someone deleted the segment "Affiliates DE" in Mautic
    And the tag rule for "affiliates" now gives the segment "Affiliates CH"
    When the design subject changes to "New subject"
    And RGE Studio sends the design with the secret "current-secret"
    Then the email segments are "Affiliates CH"

  Scenario: Two tags that give different segments leave them empty and flag the email
    Given the segments "Affiliates DE" and "Partners DE" exist
    And a tag rule for "affiliates" in any language gives the segment "Affiliates DE"
    And a tag rule for "partners" in any language gives the segment "Partners DE"
    And the design has the tags "affiliates" and "partners"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email has no segments
    And the email name starts with "[FIX EMAIL]"
    And the email description says the tag rules for affiliates and partners disagree on the list of segments

  Scenario: A segment that cannot be used is flagged
    Given a tag rule for "affiliates" in any language gives a segment that was deleted
    And the design has the tag "affiliates"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email has no segments
    And the email name starts with "[FIX EMAIL]"

  Scenario: A campaign email gets no segments
    Given the segment "Affiliates DE" exists
    And a tag rule for "affiliates" in any language gives the segment "Affiliates DE"
    And the design has the tags "affiliates" and "mautic-campaign"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email is a campaign email
    And the email has no segments

  Scenario: The type tags still choose the type
    Given a tag rule for "mautic-campaign" in any language gives the From name "Campaigns"
    And the design has the tag "mautic-campaign"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email is a campaign email
    And the email From name is "Campaigns"

  Scenario: Marketing manages the rules on their own page
    Given a Mautic user whose role has the permission RGE Studio, Tag rules, full
    When the user opens RGE Studio tag rules under Channels
    And the user saves a rule for the tag "pr" with the From name "Press team"
    Then the rule "pr" is listed with the From name "Press team"

  Scenario: The form offers the segments an email offers
    Given the published segment "Affiliates DE" and the unpublished segment "Hidden" exist
    When the user opens a new tag rule
    Then the Segments field offers "Affiliates DE" and not "Hidden"

  Scenario: A segment no longer offered stays on the rule
    Given a tag rule for "affiliates" gives a segment that was deleted
    When the user saves the rule with another From name
    Then the rule still gives that segment, shown as not available

  Scenario: A second rule for the same tag and language is rejected
    Given a tag rule for "pr" in "es" gives the From name "Prensa"
    When the user saves another rule for the tag "pr" in "es"
    Then the form says there is already a rule for this tag and language

  Scenario: A rule must give at least one setting
    When the user saves a rule for the tag "pr" with no setting
    Then the form asks for at least one setting

  Scenario: Users without the permission see no page
    Given a Mautic user whose role lacks the permission RGE Studio, Tag rules
    When the user opens the tag rules page
    Then the answer is 403 and the menu has no RGE Studio tag rules item

  Scenario: Users with view only see the list without changing it
    Given a Mautic user whose role has the permission RGE Studio, Tag rules, view
    When the user opens RGE Studio tag rules under Channels
    Then the rules are listed without New, Edit or Delete
