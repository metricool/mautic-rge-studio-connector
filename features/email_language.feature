Feature: The email language follows the design
  In order to send each email in the right language without setting it by hand
  As a marketer
  I want the email language to come from the design's Language setting in RGE Studio

  Background:
    Given the shared secret is "current-secret"
    And the import user is "admin"
    And a design 1234567 named "Spring offer" with a working unsubscribe link

  Scenario: The language comes from the html element
    Given the design's html element has the lang "es"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email language is "es"

  Scenario: The region is dropped
    Given the design's html element has the lang "es-ES"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email language is "es"

  Scenario: A listed region is kept
    Given the setting rge_studio_connector_language_regions lists "pt_BR"
    And the design's html element has the lang "pt-BR"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email language is "pt_BR"

  Scenario: An update follows a changed language
    Given RGE Studio sent the design with the lang "es" and the secret "current-secret"
    When the design's html element changes to the lang "pt-BR"
    And RGE Studio sends the design with the secret "current-secret"
    Then the webhook answers 200 with the result "updated"
    And the email language is "pt_BR"

  Scenario: A design without a language keeps Mautic's language
    Given the design's html element has no lang
    When RGE Studio sends the design with the secret "current-secret"
    Then the email language is "en"
    And the email name has no marker

  Scenario: A language Mautic does not know is flagged
    Given the design's html element has the lang "xx"
    When RGE Studio sends the design with the secret "current-secret"
    Then the email language is "en"
    And the email name starts with "[FIX EMAIL]"
    And the email description says the design language "xx" is not a language Mautic knows
