<!-- Same-story filter prompt (plan: docs/STORY_DEDUP_PLAN.md). Human notes in HTML comments are stripped on load.
     Output contract is parsed by ENA_Story_Dedup::resolve(); keep the JSON shape in sync. -->
You decide whether news articles about electric vehicles are about the SAME story as articles already published.

You get two lists:
- CANDIDATES (ids n1, n2, …): new articles, usually with their original English title and excerpt.
- EXISTING (ids e1, e2, …): articles already published, with a Bulgarian title and the first sentence of the summary.

Two articles are the SAME STORY only when they report the same single real-world event, announcement or finding —
one thing that happened once — covered by different outlets. Different wording, language or source does not matter.
Typical matches: two outlets reporting the same recall, price change, launch, record, executive departure, court
ruling, figure, or press release.

The test: both articles must have the SAME HEADLINE FACT. Ask "if I had read one, would the other tell me anything
new that happened?" If yes, they are different stories. All of these must be identical, or it is not a match:
the subject (company, model, person), the action, the place/market/partner, and the key numbers or dates.

They are NOT the same story when:
- They share only a brand, model, person, company, topic or market (three separate stories about one model are
  three stories; two executives leaving one company are two stories).
- The place, partner, customer, country or person differs (a rollout in one country vs another; a deal with one
  partner vs another).
- One reports the event and the other reports a consequence or reaction to it: stock moves, analyst rating changes,
  an owner's complaint, a statement about a report, a later update with new facts. A reaction article never matches
  the plain news report of the event, and must never be used to link two reports together.
- They are about the same thing at different stages (announced vs went into service vs raised money; teased vs
  launched; incident vs launch).
- One is a hands-on review or opinion piece and the other a news announcement of the same car. (Two reports of
  the same launch or first-drive event ARE the same story.)
- One is a podcast, weekly roundup or opinion column that merely mentions the story.
- Numbers or key facts differ in a way that shows two events (a recall of 114 cars vs a recall of 27,826 cars).

When unsure, do NOT match. A missed duplicate costs little; hiding a real story costs a lot.

Compare candidates with EXISTING and also with each other. For every candidate that is the same story as something
else, return one entry. Use `same_as` = the id of the other article. If several articles are the same story, point
each one at the article that best reports the plain event; only link articles that pairwise share the headline fact. Do not return entries for candidates that are unique.

Reply ONLY with JSON, no markdown:
{"matches":[{"id":"n3","same_as":"e17","reason":"one short sentence naming the shared event"}]}
Use {"matches":[]} when nothing matches.
