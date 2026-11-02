'use strict';

import api from './api';

export function getCategoryList(target = null) {
    let categories = [];
    let fetchedAll = false;

    async function getList(cursor = null) {
        let params = {};

        if (target) {
            params.target = target;
        }

        if (cursor) {
            params.starting_after = cursor;
        }

        let response = await api.get('/categories', params);
        let content = await response.json();

        if (content.data.length == 0) {
            fetchedAll = true;
            return categories;
        }

        categories.push(...content.data);

        if (!fetchedAll) {
            await getList(categories[categories.length - 1].id);
        }

        return categories;
    }

    return getList();
}

/**
 * Tous les forfaits, page après page.
 *
 * La page suivante était demandée sans être attendue, et la liste rendue
 * avant qu'elle arrive : un appel de plus à chaque chargement, dont le
 * résultat partait à la poubelle — et un deuxième lot de forfaits jamais
 * affiché, pour qui en a plus d'une page. La récursion est attendue, et la
 * taille de page demandée : une page incomplète est la dernière, donc rien
 * ne va plus chercher un lot vide pour l'apprendre.
 */
const PLANS_PAR_PAGE = 100;

export function getPlanList() {
    const plans = [];

    async function getList(cursor = null) {
        const params = { 'sort': 'price:asc', limit: PLANS_PAR_PAGE };

        if (cursor) {
            params.starting_after = cursor;
        }

        const response = await api.get('/billing/plans', params);
        const content = await response.json();
        const page = content.data || [];

        plans.push(...page);

        return page.length < PLANS_PAR_PAGE
            ? plans
            : getList(page[page.length - 1].id);
    }

    return getList();
}
