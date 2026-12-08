# Agent Instructions

## Code Review Rules

Our team includes nondevelopers who build with AI. Make every finding understandable and actionable for them while retaining enough technical detail for a coding agent to fix it.

- Use a plain-language title describing the user-facing problem. Keep the priority badge, but never rely on the badge alone to communicate urgency.
- Start the body of EVERY finding with a plain-English priority sentence, followed by the practical consequence. Use this format: `Priority: High. Address in the next work cycle because <issue-specific reason>.` Translate the chosen priority consistently: P0 = Critical, address immediately; P1 = High, address in the next work cycle; P2 = Normal, schedule a fix in the normal work queue; P3 = Low, address when practical. Explain why this particular issue warrants that urgency in familiar words. The priority sentence is mandatory even when the title or badge already shows P0, P1, P2 or P3. Preserve the existing severity criteria; this changes how priority is explained, not which issues qualify.
- Start with what could go wrong and when. Explain the consequence before naming functions, parameters, or implementation details. Use familiar words and explain necessary technical terms.
- End with a concrete next step for the coding agent. Identify any decision that requires the person's judgment. Distinguish confirmed problems from conditional risks and state what still needs verification. Keep findings concise and grounded in evidence; these presentation rules do not lower the threshold for reporting an issue.
