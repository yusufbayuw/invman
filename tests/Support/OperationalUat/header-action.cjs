// Native header actions may live in the secondary action group.
// Approval text is taken from the configured stage, not a fixed label.
module.exports = async function headerAction(page, labelOrId, byId = false) {
    const action = byId
        ? page.locator('[data-wo-action="' + labelOrId + '"]').first()
        : page.getByRole('button', { name: labelOrId, exact: true, includeHidden: true }).first();
    if (!(await action.isVisible())) {
        await page.getByRole('button', { name: 'Lainnya', exact: true }).click();
    }
    await action.waitFor({ state: 'visible' });
    return action;
};
