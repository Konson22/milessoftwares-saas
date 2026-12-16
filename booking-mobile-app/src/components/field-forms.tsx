import { Pressable, Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Banner } from '@/components/ui/misc';
import type { FieldAction } from '@/logbook/field-actions';

/*
 * Small pieces the asset and rental screens share (ADR-0034 phase 4).
 */

export const CONDITIONS: Record<string, string> = { new: 'New', good: 'Good', fair: 'Fair', poor: 'Poor', unusable: 'Unusable' };

export const SEVERITIES: Record<string, string> = { low: 'Low', medium: 'Medium', high: 'High', critical: 'Critical' };

export const RESTRICTIONS: Record<string, string> = { none: 'Can still be used', restricted: 'Use with care', out_of_service: 'Do not use' };

export const AVAILABILITY: Record<string, string> = {
  available: 'Available',
  restricted: 'Restricted',
  under_maintenance: 'Under maintenance',
  out_of_service: 'Out of service',
  inactive: 'Inactive',
};

/** One choice among a few, as a row of chips. */
export function Chips({ options, value, onChange, label }: { options: Record<string, string>; value: string; onChange: (value: string) => void; label?: string }) {
  return (
    <View className="gap-1.5">
      {label ? <Text className="text-sm font-medium text-slate-700">{label}</Text> : null}
      <View className="flex-row flex-wrap gap-2">
        {Object.entries(options).map(([key, text]) => {
          const on = key === value;
          return (
            <Pressable
              key={key}
              accessibilityRole="radio"
              accessibilityState={{ checked: on }}
              onPress={() => onChange(key)}
              className={`min-h-11 justify-center rounded-full border px-4 ${on ? 'border-brand-600 bg-brand-600' : 'border-slate-300 bg-white'}`}>
              <Text className={`text-sm font-medium ${on ? 'text-white' : 'text-slate-700'}`}>{text}</Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

/** What the phone still has to send about this asset or rental, and what was refused. */
export function Waiting({ actions, onDismiss }: { actions: FieldAction[]; onDismiss: (id: string) => void }) {
  if (actions.length === 0) return null;
  return (
    <View className="gap-2">
      {actions.map((a) =>
        a.refused ? (
          <View key={a.id} className="gap-2">
            <Banner tone="error">{`${a.label}: not sent. ${a.refused.message}`}</Banner>
            <Button title="Dismiss" variant="outline" onPress={() => onDismiss(a.id)} />
          </View>
        ) : (
          <Banner key={a.id} tone="info">{`${a.label}: saved on the phone, sent when you are online.`}</Banner>
        ),
      )}
    </View>
  );
}
