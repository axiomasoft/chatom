export type WidgetState = 'on' | 'off';

export function createWidget(name: string): { name: string } {
    return { name };
}

export { widgetLabel as label } from './label';
