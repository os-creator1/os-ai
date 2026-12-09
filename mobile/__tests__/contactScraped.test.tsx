import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react-native';
import { Linking } from 'react-native';
import { Scraped } from '../src/screens/ContactProfileScreen';

const f = (key: string, value: string) => ({ key, label: key, type: 'text', value });

describe('Scraped prospect details', () => {
  it('shows rating, reviews, address, hours and opens website and Google Maps links', async () => {
    const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(true as never);
    await render(<Scraped custom={[f('rating', '4.8'), f('review_count', '120'), f('website', 'https://www.partytime.com/book'), f('maps_url', 'https://maps.google.com/?cid=1'), f('address', '1 Main St'), f('city', 'Denver'), f('opening_hours', 'Mon 9-5'), f('custom_thing', 'Hello')]} />);
    expect(screen.getByText('★ 4.8 · 120 reviews')).toBeTruthy();
    expect(screen.getByText('1 Main St, Denver')).toBeTruthy();
    expect(screen.getByText('Mon 9-5')).toBeTruthy();
    expect(screen.getByText('Hello')).toBeTruthy();
    await fireEvent.press(screen.getByTestId('scraped-website'));
    expect(open).toHaveBeenCalledWith('https://www.partytime.com/book');
    await fireEvent.press(screen.getByTestId('scraped-maps'));
    expect(open).toHaveBeenCalledWith('https://maps.google.com/?cid=1');
  });
  it('renders nothing when there is no scraped data', async () => {
    await render(<Scraped custom={[]} />);
    expect(screen.queryByText('About this business')).toBeNull();
  });
});
